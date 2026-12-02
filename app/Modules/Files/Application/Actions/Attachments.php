<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Actions;

use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Collaboration\Application\Queries\DocFacts;
use App\Modules\Collaboration\Application\Queries\PostFacts;
use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Files\Application\Jobs\ForgetUploadKey;
use App\Modules\Files\Application\Jobs\ScanFile;
use App\Modules\Files\Application\Queries\FileStorageStatus;
use App\Modules\Files\Application\Queries\StorageUsage;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Events\FileChanged;
use App\Modules\Files\Domain\FileRefused;
use App\Modules\Files\Domain\PresignedUpload;
use App\Modules\Files\Domain\ScanStatus;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\OneLine;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Files on a task (spec 9). Commenters and up attach (spec 5.2); the uploader or an editor removes
 * (Undo). The browser puts the bytes at a presigned URL; completing checks they arrived as
 * announced, then the scan decides what may be downloaded and previewed.
 *
 * M6.10 (extra 1, Figma 157:26224 + dev note 2): a file can belong to a project post instead —
 * the same storage, scan and 404 rules. Only the post's author attaches (at most 10 files, 50 MB
 * each, and the plan's limit); the uploader or a project admin removes (Undo); everyone who sees
 * the project downloads, and only once ventSec said clean (rule 9). A deleted post takes its files
 * out of sight with it (404) — they are not deleted.
 *
 * M7.2 (c, Figma 167:26654 dev notes 3–4): a file can belong to a project doc — an image or an
 * attachment on the page. Editors and up attach (at most 20 a page, 50 MB each, and the plan's
 * limit) and remove (Undo); everyone who sees the project downloads, only once ventSec said clean
 * (rule 9). The page's project decides who sees the file — also while the page waits in the doc
 * trash (a duplicated page points at the original's files); purged with the page.
 */
final class Attachments
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly FileStorage $storage,
        private readonly Billing $billing,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly ActivityLog $activities,
        private readonly UndoTokens $undo,
        private readonly FileStorageStatus $storageStatus,
        private readonly StorageUsage $usage,
        private readonly PostFacts $posts,
        private readonly ProjectAccess $projects,
        private readonly DocFacts $docs,
    ) {}

    public const POST_MAX_FILES = 10;

    public const POST_MAX_MB = 50;

    public const DOC_MAX_FILES = 20;

    public const DOC_MAX_MB = 50;

    /** M7.2 (c): an upload not (yet) on the saved page still counts for a day — the draft that holds it. */
    public const DOC_DRAFT_HOURS = 24;

    /**
     * M7.2 (c): a file for a project doc (an image or an attachment), by an editor of its project.
     *
     * @param  array{name: mixed, mime: mixed, bytes: mixed}  $input
     * @return array{0: string, 1: PresignedUpload}
     */
    public function startForDoc(WorkspaceContext $context, string $docId, array $input): array
    {
        return $this->db->transaction(function () use ($context, $docId, $input): array {
            $doc = $this->docs->live([$docId])[$docId] ?? throw new ResourceNotFound;
            $role = $this->projects->roleFor($context, $doc['project_id']) ?? throw new ResourceNotFound;
            if (! $role->canEditTasks()) {
                throw new Forbidden;
            }
            if (! $this->storageStatus->available()) {
                throw FileRefused::unavailable();
            }
            $valid = Validator::make($input, [
                'name' => ['required', 'string', 'min:1', 'max:255'],
                'mime' => ['required', 'string', 'max:127', 'regex:/^[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+$/i'],
                'bytes' => ['required', 'integer', 'min:1'],
            ])->validate();
            $name = self::cleanName((string) $valid['name']);
            $mime = (string) $valid['mime'];
            $bytes = (int) $valid['bytes'];
            if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), (array) config('venttask.files.blocked_extensions'), true)) {
                throw FileRefused::blockedType();
            }
            if ($bytes > self::DOC_MAX_MB * 1024 * 1024) {
                throw FileRefused::docTooLarge(self::DOC_MAX_MB);
            }
            $limits = $this->billing->entitlementsFor((string) $context->workspaceId);
            if ($bytes > $limits->int('file.max_mb') * 1024 * 1024) {
                throw FileRefused::tooLarge();
            }
            // Twenty per page: the page row is the lock, so two uploads at once cannot both be the
            // twenty-first. What counts: every live file its saved body refers to (also a duplicated
            // page's references to the original's files — review), and this page's uploads of the
            // last day (an unsaved draft may hold them); a save above twenty is refused too
            // (ProjectDocs). A file taken off the page frees its place once that day is over.
            $this->docs->lock($docId);
            $onPage = $this->docs->fileRefs($docId);
            $count = $this->db->table('files')->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereIn('id', $onPage === [] ? [''] : $onPage)
                    ->orWhere(fn ($own) => $own->where('doc_id', $docId)->where('created_at', '>=', now()->subHours(self::DOC_DRAFT_HOURS))))
                ->count();
            if ($count >= self::DOC_MAX_FILES) {
                throw FileRefused::docTooMany(self::DOC_MAX_FILES);
            }
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:files:quota:'.$context->workspaceId]);
            if ($this->usage->bytes((string) $context->workspaceId) + $bytes > $limits->int('storage.gb') * 1024 * 1024 * 1024) {
                throw FileRefused::overQuota();
            }
            $id = (string) Str::ulid();
            $key = $context->workspaceId.'/docs/'.$docId.'/'.$id; // no file name in the key (spec 9)
            $this->db->table('files')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => null, 'doc_id' => $docId, 'uploaded_by' => $context->sub,
                'name' => mb_substr($name, 0, 255), 'mime' => mb_substr($mime, 0, 127), 'bytes' => $bytes, 'storage_key' => $key,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$id, $this->storage->presignUpload($key, $mime, $bytes)];
        });
    }

    /**
     * M6.10 (extra 1): a file for the person's own post.
     *
     * @param  array{name: mixed, mime: mixed, bytes: mixed}  $input
     * @return array{0: string, 1: PresignedUpload}
     */
    public function startForPost(WorkspaceContext $context, string $postId, array $input): array
    {
        return $this->db->transaction(function () use ($context, $postId, $input): array {
            $post = $this->posts->of($postId) ?? throw new ResourceNotFound;
            $role = $this->projects->roleFor($context, $post['project_id']) ?? throw new ResourceNotFound;
            if (! $role->canComment() || $post['author_sub'] !== $context->sub) {
                throw new Forbidden;
            }
            if (! $this->storageStatus->available()) {
                throw FileRefused::unavailable();
            }
            $valid = Validator::make($input, [
                'name' => ['required', 'string', 'min:1', 'max:255'],
                'mime' => ['required', 'string', 'max:127', 'regex:/^[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+$/i'],
                'bytes' => ['required', 'integer', 'min:1'],
            ])->validate();
            $name = self::cleanName((string) $valid['name']);
            $mime = (string) $valid['mime'];
            $bytes = (int) $valid['bytes'];
            if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), (array) config('venttask.files.blocked_extensions'), true)) {
                throw FileRefused::blockedType();
            }
            $limits = $this->billing->entitlementsFor((string) $context->workspaceId);
            if ($bytes > self::POST_MAX_MB * 1024 * 1024) {
                throw FileRefused::postTooLarge(self::POST_MAX_MB);
            }
            if ($bytes > $limits->int('file.max_mb') * 1024 * 1024) {
                throw FileRefused::tooLarge();
            }
            // Ten per post: the post row is the lock, so two uploads at once cannot both be the tenth.
            $this->posts->lock($postId);
            if ($this->db->table('files')->where('post_id', $postId)->whereNull('deleted_at')->count() >= self::POST_MAX_FILES) {
                throw FileRefused::tooMany(self::POST_MAX_FILES);
            }
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:files:quota:'.$context->workspaceId]);
            if ($this->usage->bytes((string) $context->workspaceId) + $bytes > $limits->int('storage.gb') * 1024 * 1024 * 1024) {
                throw FileRefused::overQuota();
            }
            $id = (string) Str::ulid();
            $key = $context->workspaceId.'/posts/'.$postId.'/'.$id; // no file name in the key (spec 9)
            $this->db->table('files')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => null, 'post_id' => $postId, 'uploaded_by' => $context->sub,
                'name' => mb_substr($name, 0, 255), 'mime' => mb_substr($mime, 0, 127), 'bytes' => $bytes, 'storage_key' => $key,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$id, $this->storage->presignUpload($key, $mime, $bytes)];
        });
    }

    /**
     * @param  array{name: mixed, mime: mixed, bytes: mixed}  $input
     * @return array{0: string, 1: PresignedUpload} the new file's id and where to put its bytes
     */
    public function start(WorkspaceContext $context, string $taskId, array $input): array
    {
        return $this->db->transaction(function () use ($context, $taskId, $input): array {
            if (! $this->roleOn($context, $taskId)->canComment()) {
                throw new Forbidden;
            }
            // No file store, or an incomplete one (H3, M6.0 B10): said plainly, nothing pretends to be stored.
            if (! $this->storageStatus->available()) {
                throw FileRefused::unavailable();
            }
            // Visibility and role first (404 / 403), then the announced file (422).
            $valid = Validator::make($input, [
                'name' => ['required', 'string', 'min:1', 'max:255'],
                'mime' => ['required', 'string', 'max:127', 'regex:/^[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+$/i'],
                'bytes' => ['required', 'integer', 'min:1'],
            ])->validate();
            $name = self::cleanName((string) $valid['name']);
            $mime = (string) $valid['mime'];
            $bytes = (int) $valid['bytes'];
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($extension, (array) config('venttask.files.blocked_extensions'), true)) {
                throw FileRefused::blockedType();
            }
            $limits = $this->billing->entitlementsFor((string) $context->workspaceId);
            if ($bytes > $limits->int('file.max_mb') * 1024 * 1024) {
                throw FileRefused::tooLarge();
            }
            // Serialise uploads of one workspace so two at once cannot both fit into the last gigabyte.
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:files:quota:'.$context->workspaceId]);
            $used = $this->usage->bytes((string) $context->workspaceId);
            if ($used + $bytes > $limits->int('storage.gb') * 1024 * 1024 * 1024) {
                throw FileRefused::overQuota();
            }

            $id = (string) Str::ulid();
            $key = $context->workspaceId.'/'.$taskId.'/'.$id; // no file name in the key (spec 9)
            $this->db->table('files')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'uploaded_by' => $context->sub,
                'name' => mb_substr($name, 0, 255), 'mime' => mb_substr($mime, 0, 127), 'bytes' => $bytes, 'storage_key' => $key,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$id, $this->storage->presignUpload($key, $mime, $bytes)];
        });
    }

    /**
     * M6.6 E3: a file sent with a public form — an outsider's, so only an allowlist of everyday
     * types, at most the form limit (and the plan's), into the workspace quota like any other. No
     * role: the caller is the form's own system actor ("system:form:{id}") in the form's workspace scope.
     *
     * @param  array{name: mixed, mime: mixed, bytes: mixed}  $input
     * @return array{0: string, 1: PresignedUpload}
     */
    public function startForForm(WorkspaceContext $context, string $taskId, string $formId, array $input): array
    {
        return $this->db->transaction(function () use ($context, $taskId, $formId, $input): array {
            if (! $this->storageStatus->available()) {
                throw FileRefused::unavailable();
            }
            $valid = Validator::make($input, [
                'name' => ['required', 'string', 'min:1', 'max:255'],
                'mime' => ['required', 'string', 'max:127'],
                'bytes' => ['required', 'integer', 'min:1'],
            ])->validate();
            $name = self::cleanName((string) $valid['name']);
            $mime = strtolower((string) $valid['mime']);
            $bytes = (int) $valid['bytes'];
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($extension, (array) config('venttask.files.blocked_extensions'), true) || ! in_array($mime, (array) config('venttask.forms.file_types'), true)) {
                throw FileRefused::blockedType();
            }
            $limits = $this->billing->entitlementsFor((string) $context->workspaceId);
            if ($bytes > min($limits->int('file.max_mb'), (int) config('venttask.forms.file_max_mb')) * 1024 * 1024) {
                throw FileRefused::tooLarge();
            }
            // What one form may announce in a day (final M6 review, S1): outsiders cannot keep the
            // store busy with endless presigned uploads, whatever the per-address limits.
            $dayKey = 'form-upload-bytes:'.$formId;
            if (RateLimiter::attempts($dayKey) + $bytes > max(1, (int) config('venttask.forms.daily_upload_mb', 1024)) * 1024 * 1024) {
                throw FileRefused::formDailyLimit(RateLimiter::availableIn($dayKey));
            }
            RateLimiter::increment($dayKey, 86400, $bytes);
            // An unfinished form upload is no reservation (StorageUsage): checked here against what is
            // stored, and again on completion against what arrived.
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:files:quota:'.$context->workspaceId]);
            $used = $this->usage->bytes((string) $context->workspaceId);
            if ($used + $bytes > $limits->int('storage.gb') * 1024 * 1024 * 1024) {
                throw FileRefused::overQuota();
            }
            $id = (string) Str::ulid();
            $key = $context->workspaceId.'/'.$taskId.'/'.$id;
            $this->db->table('files')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'uploaded_by' => $context->sub, 'origin' => 'form',
                'name' => mb_substr($name, 0, 255), 'mime' => mb_substr($mime, 0, 127), 'bytes' => $bytes, 'storage_key' => $key,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$id, $this->storage->presignUpload($key, $mime, $bytes)];
        });
    }

    /** M6.6 E3: the form page says its PUT is done — the same checks and scan as a member's upload. */
    public function completeForForm(WorkspaceContext $context, string $taskId, string $fileId): void
    {
        $this->db->transaction(function () use ($context, $taskId, $fileId): void {
            $file = $this->db->table('files')->where('id', $fileId)->where('task_id', $taskId)->where('origin', 'form')->whereNull('deleted_at')->lockForUpdate()->first();
            if ($file === null) {
                throw new ResourceNotFound;
            }
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:files:quota:'.$context->workspaceId]);
            $this->finish($context, $file, checkQuota: true);
        });
        ScanFile::dispatch((string) $context->workspaceId, $fileId)->afterCommit();
    }

    /** The browser says its PUT is done: check what arrived, then scan it (a job). */
    public function complete(WorkspaceContext $context, string $fileId): object
    {
        $file = $this->db->transaction(function () use ($context, $fileId): object {
            $file = $this->find($context, $fileId);
            if ($file->uploaded_by !== $context->sub) {
                throw new Forbidden;
            }

            return $this->finish($context, $file);
        });
        ScanFile::dispatch((string) $context->workspaceId, $fileId)->afterCommit();

        return $this->db->table('files')->where('id', $fileId)->first() ?? $file;
    }

    /** Moves an arrived upload to its final key (or drops it when it is not what was announced). */
    /** @param  bool  $checkQuota  a form upload: it reserved nothing, so what arrived must still fit */
    private function finish(WorkspaceContext $context, object $file, bool $checkQuota = false): object
    {
        $fileId = (string) $file->id;
        if ($file->upload_status === 'complete') {
            return $file; // idempotent
        }
        // The upload URL stays writable until it expires: what is scanned and downloaded is a copy
        // under a key the browser never learns, so a second PUT cannot swap the bytes after the scan.
        $uploadKey = (string) $file->storage_key;
        $finalKey = $uploadKey.'/'.Str::lower(Str::random(40));
        $stat = null;
        if ($this->storage->exists($uploadKey)) {
            $this->storage->copy($uploadKey, $finalKey);
            $stat = $this->storage->stat($finalKey);
        }
        $this->storage->delete($uploadKey);
        if ($stat === null || $stat['bytes'] !== (int) $file->bytes) {
            // Not what was announced (or nothing): it is not kept.
            if ($stat !== null) {
                $this->storage->delete($finalKey);
            }
            $this->db->table('files')->where('id', $fileId)->delete();
            throw FileRefused::notArrived();
        }
        if ($checkQuota && $this->usage->bytes((string) $context->workspaceId) + $stat['bytes'] > $this->billing->entitlementsFor((string) $context->workspaceId)->int('storage.gb') * 1024 * 1024 * 1024) {
            $this->storage->delete($finalKey);
            $this->db->table('files')->where('id', $fileId)->delete();
            throw FileRefused::overQuota();
        }
        ForgetUploadKey::dispatch($uploadKey)->delay(now()->addSeconds((int) config('venttask.files.presign_seconds') + 60))->afterCommit();
        $this->db->table('files')->where('id', $fileId)->update(['upload_status' => 'complete', 'storage_key' => $finalKey, 'updated_at' => now()]);
        $file->storage_key = $finalKey;
        $this->audit->record('file.attached', $context->workspaceId, 'file', $fileId, null, self::owner($file) + ['bytes' => (int) $file->bytes], $context->sub);
        $this->activity($context, $file, 'file_attached', null, ['file' => (string) $file->name]);
        $this->outbox->record(self::changed('attached', $context, $file));

        return $file;
    }

    /** A five-minute link that downloads (attachment) — never for an infected file. */
    public function downloadUrl(WorkspaceContext $context, string $fileId): string
    {
        $file = $this->find($context, $fileId);
        if ($file->upload_status !== 'complete') {
            throw new ResourceNotFound;
        }
        $status = ScanStatus::from((string) $file->scan_status);
        // M6.6 E3: an outsider's file (a public form) opens only once ventSec said clean (rule 9).
        // M6.10: a post's file too — it is shown to the whole project, so only a clean one opens.
        // M7.2: a doc's file too (Figma 167:26654 dev note 3: infected never opens, scanning waits).
        $strict = ($file->origin ?? null) !== null || ($file->post_id ?? null) !== null || ($file->doc_id ?? null) !== null;
        if (! $status->allowsDownload() || ($strict && $status !== ScanStatus::Clean)) {
            throw $status === ScanStatus::Infected ? FileRefused::infected() : FileRefused::scanning();
        }
        $this->audit->record('file.downloaded', $context->workspaceId, 'file', $fileId, null, null, $context->sub);

        return $this->storage->presignDownload((string) $file->storage_key, (string) $file->name, (int) config('venttask.files.presign_seconds'));
    }

    /** The re-encoded thumbnail, only of a clean file. */
    public function previewUrl(WorkspaceContext $context, string $fileId): string
    {
        $file = $this->find($context, $fileId);
        if (! ScanStatus::from((string) $file->scan_status)->allowsPreview() || $file->thumbnail_key === null) {
            throw new ResourceNotFound;
        }

        return $this->storage->presignPreview((string) $file->thumbnail_key, (int) config('venttask.files.presign_seconds'));
    }

    public function remove(WorkspaceContext $context, string $fileId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $fileId): IssuedUndo {
            $file = $this->find($context, $fileId);
            $role = $this->ownerRole($context, $file);
            // A task's file: its uploader or an editor. A post's file: its uploader or a project admin (like the post).
            // M7.2: a doc's file — whoever may edit the page (editors and up).
            $allowed = match (true) {
                ($file->doc_id ?? null) !== null => $role->canEditTasks(),
                ($file->post_id ?? null) === null => $file->uploaded_by === $context->sub || $role->canEditTasks(),
                default => ($file->uploaded_by === $context->sub && $role->canComment()) || $role->canManage(),
            };
            if (! $allowed) {
                throw new Forbidden;
            }
            $this->db->table('files')->where('id', $fileId)->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
            $this->audit->record('file.removed', $context->workspaceId, 'file', $fileId, null, self::owner($file), $context->sub);
            $this->activity($context, $file, 'file_removed', ['file' => (string) $file->name], null);
            $this->outbox->record(self::changed('removed', $context, $file));

            return $this->undo->issue(RestoreFile::class, ['file_id' => $fileId]);
        });
    }

    public function restore(WorkspaceContext $context, string $fileId): void
    {
        $this->db->transaction(function () use ($context, $fileId): void {
            $file = $this->db->table('files')->where('id', $fileId)->whereNotNull('deleted_at')->lockForUpdate()->first();
            if ($file === null) {
                return;
            }
            $this->ownerRole($context, $file);
            $this->db->table('files')->where('id', $fileId)->update(['deleted_at' => null, 'deleted_by' => null, 'updated_at' => now()]);
            $this->audit->record('file.restored', $context->workspaceId, 'file', $fileId, null, self::owner($file), $context->sub);
            $this->activity($context, $file, 'file_attached', null, ['file' => (string) $file->name]);
            $this->outbox->record(self::changed('restored', $context, $file));
        });
    }

    /** A live file of a task — or of a live post of a project — the person can see (404 otherwise). */
    private function find(WorkspaceContext $context, string $fileId): object
    {
        $file = $this->db->table('files')->where('id', $fileId)->whereNull('deleted_at')->first();
        if ($file === null) {
            throw new ResourceNotFound;
        }
        $this->ownerRole($context, $file);

        return $file;
    }

    /**
     * The person's role where the file lives: its task, or its post's project (a deleted post: 404),
     * or its doc's project (M7.2 — also while the page is in the doc trash; a purged one: 404).
     */
    private function ownerRole(WorkspaceContext $context, object $file): ProjectRole
    {
        if (($file->doc_id ?? null) !== null) {
            $project = $this->docs->projectOf(trim((string) $file->doc_id)) ?? throw new ResourceNotFound;

            return $this->projects->roleFor($context, $project) ?? throw new ResourceNotFound;
        }
        if (($file->post_id ?? null) === null) {
            return $this->roleOn($context, (string) $file->task_id);
        }
        $post = $this->posts->of(trim((string) $file->post_id)) ?? throw new ResourceNotFound;

        return $this->projects->roleFor($context, $post['project_id']) ?? throw new ResourceNotFound;
    }

    /** @return array<string, string> what the audit says the file belongs to */
    private static function owner(object $file): array
    {
        return match (true) {
            ($file->doc_id ?? null) !== null => ['doc_id' => trim((string) $file->doc_id)],
            ($file->post_id ?? null) !== null => ['post_id' => trim((string) $file->post_id)],
            default => ['task_id' => trim((string) $file->task_id)],
        };
    }

    /**
     * A task's timeline only — a post or a doc has none.
     *
     * @param  array<string, string>|null  $before
     * @param  array<string, string>|null  $after
     */
    private function activity(WorkspaceContext $context, object $file, string $kind, ?array $before, ?array $after): void
    {
        if (($file->post_id ?? null) === null && ($file->doc_id ?? null) === null) {
            $this->activities->record($context, (string) $file->task_id, $kind, $before, $after);
        }
    }

    private static function changed(string $kind, WorkspaceContext $context, object $file): FileChanged
    {
        return new FileChanged($kind, (string) $context->workspaceId, trim((string) ($file->task_id ?? '')), (string) $file->id, (string) $context->sub, postId: trim((string) ($file->post_id ?? '')), docId: trim((string) ($file->doc_id ?? '')));
    }

    private function roleOn(WorkspaceContext $context, string $taskId): ProjectRole
    {
        return $this->tasks->roleForId($context, $taskId) ?? throw new ResourceNotFound;
    }

    /**
     * M6.11 review (security minor 2): a file's name is one plain line — control characters,
     * separators and bidi overrides become spaces (it reaches e-mail subjects); nothing else left is a 422.
     */
    private static function cleanName(string $name): string
    {
        $clean = OneLine::of($name);
        if ($clean === '') {
            throw ValidationException::withMessages(['name' => [trans('validation.required', ['attribute' => 'name'])]]);
        }

        return $clean;
    }
}

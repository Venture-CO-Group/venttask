<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Actions;

use App\Modules\Billing\Domain\Contracts\Billing;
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
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Files on a task (spec 9). Commenters and up attach (spec 5.2); the uploader or an editor removes
 * (Undo). The browser puts the bytes at a presigned URL; completing checks they arrived as
 * announced, then the scan decides what may be downloaded and previewed.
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
    ) {}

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
            $name = (string) $valid['name'];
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
            $name = (string) $valid['name'];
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
        $this->audit->record('file.attached', $context->workspaceId, 'file', $fileId, null, ['task_id' => $file->task_id, 'bytes' => (int) $file->bytes], $context->sub);
        $this->activities->record($context, (string) $file->task_id, 'file_attached', null, ['file' => (string) $file->name]);
        $this->outbox->record(new FileChanged('attached', (string) $context->workspaceId, (string) $file->task_id, $fileId, $context->sub));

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
        if (! $status->allowsDownload() || (($file->origin ?? null) !== null && $status !== ScanStatus::Clean)) {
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
            if ($file->uploaded_by !== $context->sub && ! $this->roleOn($context, (string) $file->task_id)->canEditTasks()) {
                throw new Forbidden;
            }
            $this->db->table('files')->where('id', $fileId)->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
            $this->audit->record('file.removed', $context->workspaceId, 'file', $fileId, null, null, $context->sub);
            $this->activities->record($context, (string) $file->task_id, 'file_removed', ['file' => (string) $file->name], null);
            $this->outbox->record(new FileChanged('removed', (string) $context->workspaceId, (string) $file->task_id, $fileId, $context->sub));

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
            $this->roleOn($context, (string) $file->task_id);
            $this->db->table('files')->where('id', $fileId)->update(['deleted_at' => null, 'deleted_by' => null, 'updated_at' => now()]);
            $this->audit->record('file.restored', $context->workspaceId, 'file', $fileId, null, null, $context->sub);
            $this->activities->record($context, (string) $file->task_id, 'file_attached', null, ['file' => (string) $file->name]);
            $this->outbox->record(new FileChanged('restored', (string) $context->workspaceId, (string) $file->task_id, $fileId, $context->sub));
        });
    }

    /** A live file of a task the person can see (404 otherwise). */
    private function find(WorkspaceContext $context, string $fileId): object
    {
        $file = $this->db->table('files')->where('id', $fileId)->whereNull('deleted_at')->first();
        if ($file === null) {
            throw new ResourceNotFound;
        }
        $this->roleOn($context, (string) $file->task_id);

        return $file;
    }

    private function roleOn(WorkspaceContext $context, string $taskId): ProjectRole
    {
        return $this->tasks->roleForId($context, $taskId) ?? throw new ResourceNotFound;
    }
}

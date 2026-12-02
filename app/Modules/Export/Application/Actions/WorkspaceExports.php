<?php

declare(strict_types=1);

namespace App\Modules\Export\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Export\Application\Jobs\BuildWorkspaceExport;
use App\Modules\Export\Application\Queries\ProjectExport;
use App\Modules\Export\Domain\Events\ExportFinished;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\FileRefused;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Throwable;

/**
 * spec 11.6, 5.3: owners and admins take the whole workspace out — one JSON archive (projects,
 * tasks, comments, members, labels, fields) and the list of attachments with their in-app download
 * links — the tasks' files (task_id) and, since the closing review (R9), the project posts' files
 * (task_id null; post_id and project_id: listed under the post's project). Built in the background; ready → e-mail and Inbox; downloadable for 7 days.
 */
final class WorkspaceExports
{
    public const DAYS = 7;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly ProjectExport $projects,
        private readonly ProjectAccess $access,
        private readonly WorkspaceMembers $members,
        private readonly AccountSettings $accounts,
        private readonly MembershipRole $roles,
        private readonly FileStorage $storage,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
    ) {}

    public static function requireExporter(WorkspaceContext $context): void
    {
        if (! in_array($context->role, ['owner', 'admin'], true)) {
            throw new Forbidden;
        }
    }

    public function request(WorkspaceContext $context): string
    {
        // No file store yet (H3): the upload / archive has nowhere to go — said plainly.
        if (config('venttask.drivers.file_storage') === 'off') {
            throw FileRefused::unavailable();
        }
        self::requireExporter($context);
        $id = (string) Str::ulid();
        $this->db->table('export_runs')->insert(['id' => $id, 'workspace_id' => $context->workspaceId, 'created_by' => $context->sub, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('export.requested', $context->workspaceId, 'export_run', $id, null, null, $context->sub);
        BuildWorkspaceExport::dispatch((string) $context->workspaceId, $id)->afterCommit();

        return $id;
    }

    /** The background build. */
    public function build(string $workspaceId, string $exportId): void
    {
        $system = WorkspaceContext::scoped('system:export', $workspaceId, 'owner');
        $run = $this->scope->run($system, fn () => $this->db->table('export_runs')->where('id', $exportId)->first());
        if ($run === null || $run->status !== 'queued') {
            return;
        }
        $role = $this->scope->run($system, fn (): ?string => $this->roles->of((string) $run->created_by, $workspaceId));
        $context = WorkspaceContext::scoped((string) $run->created_by, $workspaceId, $role ?? 'guest');

        try {
            if (! in_array($role, ['owner', 'admin'], true)) {
                throw new Forbidden; // no longer allowed: nothing is built
            }
            $this->scope->run($context, fn () => $this->db->table('export_runs')->where('id', $exportId)->update(['status' => 'running', 'updated_at' => now()]));
            [$archive, $counts] = $this->scope->run($context, fn (): array => $this->archive($context));
            $bytes = (string) json_encode($archive, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            $key = "{$workspaceId}/exports/{$exportId}.json";
            $this->storage->put($key, $bytes, 'application/json');
            $this->finish($context, $exportId, 'done', ['file_key' => $key, 'bytes' => strlen($bytes), 'counts' => json_encode($counts, JSON_THROW_ON_ERROR), 'expires_at' => now()->addDays(self::DAYS)]);
        } catch (Throwable $e) {
            report($e);
            $this->finish($context, $exportId, 'failed', []);
        }
    }

    /** A short-lived link that always downloads (rule 9). */
    public function download(WorkspaceContext $context, string $exportId): string
    {
        self::requireExporter($context);
        $run = $this->db->table('export_runs')->where('id', $exportId)->first() ?? throw new ResourceNotFound;
        // The archive holds what its requester sees (their private projects too): it is theirs alone.
        if ($run->created_by !== $context->sub || $run->status !== 'done' || ! is_string($run->file_key) || strtotime((string) $run->expires_at) < now()->getTimestamp()) {
            throw new ResourceNotFound;
        }
        $this->audit->record('export.downloaded', $context->workspaceId, 'export_run', $exportId, null, null, $context->sub);

        return $this->storage->presignDownload((string) $run->file_key, 'venttask-export-'.substr((string) $run->created_at, 0, 10).'.json', 300);
    }

    /** Daily: archives past their week leave the storage. */
    public function expire(ConnectionInterface $owner): int
    {
        $count = 0;
        foreach ($owner->table('export_runs')->where('status', 'done')->where('expires_at', '<', now())->get(['id', 'file_key']) as $run) {
            if (is_string($run->file_key)) {
                $this->storage->delete($run->file_key);
            }
            $owner->table('export_runs')->where('id', $run->id)->update(['status' => 'expired', 'file_key' => null, 'updated_at' => now()]);
            $count++;
        }

        return $count;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, int>}
     */
    private function archive(WorkspaceContext $context): array
    {
        $workspace = $this->db->table('workspaces')->where('id', $context->workspaceId)->first(['name', 'slug']);
        $members = $this->members->handle($context);
        $contacts = $this->accounts->contacts(array_column($members, 'sub'));
        $projectIds = $this->db->table('projects')->whereNull('deleted_at')->orderBy('created_at')->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
        $projects = [];
        $tasks = 0;
        $taskIds = [];
        $visible = $this->access->visibleIds($context, $projectIds);
        foreach ($visible as $projectId) {
            $export = $this->projects->read($context, $projectId, withComments: true);
            $tasks += count($export['tasks']);
            $taskIds = [...$taskIds, ...array_column($export['tasks'], 'id')];
            $projects[] = ['id' => $export['project']['id'], 'name' => $export['project']['name'], 'fields' => $export['fields'], ...ExportFiles::asanaShape($export)];
        }
        $slug = (string) ($workspace->slug ?? '');
        // Only the files of the tasks in this archive: never one of a project or a private task the requester does not see (rule 2).
        $files = collect();
        foreach (array_chunk(array_values(array_unique($taskIds)), 1000) as $chunk) {
            $files = $files->merge($this->db->table('files')->whereIn('task_id', $chunk)->whereNull('deleted_at')->where('upload_status', 'complete')->where('scan_status', '!=', 'infected')
                ->orderBy('created_at')->get(['id', 'task_id', 'name', 'bytes', 'mime', 'created_at']));
        }
        // Closing review R9: the files on the posts of the projects in this archive (M6.10 extra 1), each
        // listed under its post's project (project_id, post_id; no task) — a live post's, never a
        // project's the requester does not see.
        $postFiles = collect();
        foreach (array_chunk(array_values($visible), 1000) as $chunk) {
            $postFiles = $postFiles->merge($this->db->table('files as f')->join('project_posts as p', 'p.id', '=', 'f.post_id')
                ->whereIn('p.project_id', $chunk)->whereNull('p.deleted_at')
                ->whereNull('f.deleted_at')->where('f.upload_status', 'complete')->where('f.scan_status', '!=', 'infected')
                ->orderBy('f.created_at')->get(['f.id', 'f.post_id', 'p.project_id', 'f.name', 'f.bytes', 'f.mime', 'f.created_at']));
        }
        // M7.2 (c): the images and attachments on the docs of those projects — a live page's, each
        // listed under its page's project (project_id, doc_id; no task).
        $docFiles = collect();
        foreach (array_chunk(array_values($visible), 1000) as $chunk) {
            $docFiles = $docFiles->merge($this->db->table('files as f')->join('project_docs as d', 'd.id', '=', 'f.doc_id')
                ->whereIn('d.project_id', $chunk)->whereNull('d.deleted_at')
                ->whereNull('f.deleted_at')->where('f.upload_status', 'complete')->where('f.scan_status', '!=', 'infected')
                ->orderBy('f.created_at')->get(['f.id', 'f.doc_id', 'd.project_id', 'f.name', 'f.bytes', 'f.mime', 'f.created_at']));
        }
        $download = fn (object $f): string => rtrim((string) config('app.url'), '/')."/api/v1/w/{$slug}/files/{$f->id}/download";

        return [[
            'venttask_export' => ['version' => 1, 'exported_at' => gmdate('Y-m-d\TH:i:s\Z'), 'workspace' => ['name' => (string) ($workspace->name ?? '')]],
            'members' => array_map(fn (array $m): array => ['sub' => $m['sub'], 'name' => $m['name'], 'role' => $m['role'], 'email' => $contacts[$m['sub']]['email'] ?? null], $members),
            'labels' => $this->db->table('labels')->whereNull('deleted_at')->orderBy('name')->get(['name', 'color'])->map(fn (object $l): array => ['name' => (string) $l->name, 'color' => (string) $l->color])->all(),
            'projects' => $projects,
            // Each file by its in-app download (it checks who may see it; links never expire into the open).
            'attachments' => [
                ...$files->map(fn (object $f): array => ['id' => (string) $f->id, 'task_id' => trim((string) $f->task_id), 'name' => (string) $f->name, 'bytes' => (int) $f->bytes, 'mime' => (string) $f->mime,
                    'download' => $download($f)])->all(),
                ...$postFiles->map(fn (object $f): array => ['id' => (string) $f->id, 'task_id' => null, 'post_id' => trim((string) $f->post_id), 'project_id' => trim((string) $f->project_id),
                    'name' => (string) $f->name, 'bytes' => (int) $f->bytes, 'mime' => (string) $f->mime, 'download' => $download($f)])->all(),
                ...$docFiles->map(fn (object $f): array => ['id' => (string) $f->id, 'task_id' => null, 'doc_id' => trim((string) $f->doc_id), 'project_id' => trim((string) $f->project_id),
                    'name' => (string) $f->name, 'bytes' => (int) $f->bytes, 'mime' => (string) $f->mime, 'download' => $download($f)])->all(),
            ],
        ], ['projects' => count($projects), 'tasks' => $tasks, 'members' => count($members), 'attachments' => $files->count() + $postFiles->count() + $docFiles->count()]];
    }

    /** @param  array<string, mixed>  $values */
    private function finish(WorkspaceContext $context, string $exportId, string $status, array $values): void
    {
        $this->scope->run(WorkspaceContext::scoped('system:export', (string) $context->workspaceId, 'owner'), function () use ($context, $exportId, $status, $values): void {
            $this->db->table('export_runs')->where('id', $exportId)->update([...$values, 'status' => $status, 'finished_at' => now(), 'updated_at' => now()]);
            $this->audit->record('export.'.$status, $context->workspaceId, 'export_run', $exportId, null, null, $context->sub);
            $this->outbox->record(new ExportFinished($status === 'done' ? 'ready' : 'failed', (string) $context->workspaceId, $exportId, $context->sub));
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Export\Application\Actions;

use App\Modules\Export\Application\Jobs\BuildProjectExport;
use App\Modules\Export\Application\Queries\ProjectExport;
use App\Modules\Export\Domain\Events\ExportFinished;
use App\Modules\Export\Domain\ExportRefused;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\FileRefused;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * M6.10 extra 4 — "Export…" (Figma 156:26226, dev note 3 of 156:26360): CSV or JSON with the
 * options (completed tasks, subtasks as rows, comments). A small project downloads at once; one
 * above `venttask.exports.direct_max_tasks` is built in the background (Horizon) into the Files
 * storage and arrives as an Inbox line whose link is signed, personal (only the requester's session
 * opens it), expires after 24 h and always downloads as an attachment (rule 9). The file holds
 * what its requester saw when it was built — the build checks again that they still see the project.
 */
final class ProjectExports
{
    public const FORMATS = ['csv', 'json'];

    /** Seconds after the job's timeout an open run is still taken as live (the queue's own slack). */
    public const STALE_MARGIN = 120;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly ProjectExport $projects,
        private readonly MembershipRole $roles,
        private readonly FileStorage $storage,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array{completed: bool, subtasks: bool, comments: bool}  $options
     * @return array{mode: 'direct'|'queued', id: string|null}
     */
    public function request(WorkspaceContext $context, string $projectId, string $format, array $options): array
    {
        if ($this->projects->size($context, $projectId) <= (int) config('venttask.exports.direct_max_tasks', 1000)) {
            return ['mode' => 'direct', 'id' => null];
        }
        if (config('venttask.drivers.file_storage') === 'off') {
            throw FileRefused::unavailable();
        }
        // Closing review S4: one queued or running build per person and project (the same one is
        // answered again), and at most `venttask.exports.queued_per_hour` new ones an hour per person.
        $this->db->statement('select pg_advisory_xact_lock(hashtext(?))', ["project-export:{$context->sub}:{$projectId}"]);
        $mine = fn () => $this->db->table('export_runs')->where('created_by', $context->sub)->whereNotNull('project_id');
        // Closing re-review: an open run is live only while its worker can still be at it (the job's
        // timeout + a margin); one a dead worker left behind is marked failed and a new build starts.
        $live = now()->subSeconds(BuildProjectExport::TIMEOUT + self::STALE_MARGIN);
        foreach ($mine()->where('project_id', $projectId)->whereIn('status', ['queued', 'running'])->orderBy('created_at')->get(['id', 'updated_at']) as $open) {
            if (Carbon::parse((string) $open->updated_at)->greaterThan($live)) {
                return ['mode' => 'queued', 'id' => trim((string) $open->id)];
            }
            $this->abandon((string) $context->workspaceId, trim((string) $open->id));
        }
        $hourAgo = now()->subHour();
        $recent = $mine()->where('created_at', '>', $hourAgo)->orderBy('created_at')->pluck('created_at')->all();
        $limit = (int) config('venttask.exports.queued_per_hour', 10);
        if (count($recent) >= $limit) {
            throw ExportRefused::tooMany((int) now()->diffInSeconds(Carbon::parse((string) $recent[0])->addHour(), true));
        }
        $id = (string) Str::ulid();
        $this->db->table('export_runs')->insert([
            'id' => $id, 'workspace_id' => $context->workspaceId, 'created_by' => $context->sub, 'status' => 'queued',
            'project_id' => $projectId, 'format' => $format, 'options' => json_encode($options, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit->record('export.requested', $context->workspaceId, 'project', $projectId, null, ['export_id' => $id, 'format' => $format], $context->sub);
        BuildProjectExport::dispatch((string) $context->workspaceId, $id)->afterCommit();

        return ['mode' => 'queued', 'id' => $id];
    }

    /** The background build: as its requester, with their role now. */
    public function build(string $workspaceId, string $exportId): void
    {
        $system = WorkspaceContext::scoped('system:export', $workspaceId, 'owner');
        $run = $this->scope->run($system, fn () => $this->db->table('export_runs')->where('id', $exportId)->first());
        if ($run === null || $run->status !== 'queued' || $run->project_id === null) {
            return;
        }
        $role = $this->scope->run($system, fn (): ?string => $this->roles->of((string) $run->created_by, $workspaceId));
        $context = WorkspaceContext::scoped((string) $run->created_by, $workspaceId, $role ?? 'guest');
        $projectId = trim((string) $run->project_id);
        $options = json_decode((string) ($run->options ?? '{}'), true) ?: [];
        try {
            if ($role === null) {
                throw new ResourceNotFound; // no longer a member: nothing is built
            }
            [$bytes, $name] = $this->scope->run($context, function () use ($context, $projectId, $run, $options, $exportId): array {
                $this->db->table('export_runs')->where('id', $exportId)->update(['status' => 'running', 'updated_at' => now()]);
                $data = $this->projects->read($context, $projectId, (bool) ($options['comments'] ?? false), (bool) ($options['completed'] ?? true), (bool) ($options['subtasks'] ?? true));
                $format = $run->format === 'json' ? 'json' : 'csv';

                return [$format === 'json' ? ExportFiles::json($data) : ExportFiles::csv($data, (bool) ($options['comments'] ?? false)), ExportFiles::filename($data['project']['name'], $format)];
            });
            $key = "{$workspaceId}/exports/{$exportId}.".($run->format === 'json' ? 'json' : 'csv');
            $this->storage->put($key, $bytes, $run->format === 'json' ? 'application/json' : 'text/csv');
            $expires = now()->addHours((int) config('venttask.exports.link_hours', 24));
            $this->finish($context, $exportId, $projectId, 'done', ['file_key' => $key, 'bytes' => strlen($bytes), 'counts' => json_encode(['name' => $name], JSON_THROW_ON_ERROR), 'expires_at' => $expires], $expires->toIso8601ZuluString());
        } catch (Throwable $e) {
            if (! $e instanceof ResourceNotFound) {
                report($e);
            }
            $this->finish($context, $exportId, $projectId, 'failed', [], null);
        }
    }

    /**
     * A build that will not finish (its worker failed, timed out or died): the run is failed and its
     * requester told — unless it already finished. Called by the job's failed() hook, and for a run
     * found stale by the next request.
     */
    public function abandon(string $workspaceId, string $exportId): void
    {
        $system = WorkspaceContext::scoped('system:export', $workspaceId, 'owner');
        $run = $this->scope->run($system, fn () => $this->db->table('export_runs')->where('id', $exportId)->whereIn('status', ['queued', 'running'])->first(['created_by', 'project_id']));
        if ($run === null || $run->project_id === null) {
            return;
        }
        $this->finish(WorkspaceContext::scoped((string) $run->created_by, $workspaceId, 'member'), $exportId, trim((string) $run->project_id), 'failed', [], null);
    }

    /**
     * The signed link's target: a short-lived attachment download — for its requester only, while
     * the link and the file live. Anything else is 404 (never which, never whose).
     */
    public function download(WorkspaceContext $context, string $exportId): string
    {
        $run = $this->db->table('export_runs')->where('id', $exportId)->first();
        if ($run === null || $run->project_id === null || $run->created_by !== $context->sub || $run->status !== 'done'
            || ! is_string($run->file_key) || $run->expires_at === null || strtotime((string) $run->expires_at) < now()->getTimestamp()) {
            throw new ResourceNotFound;
        }
        $counts = json_decode((string) ($run->counts ?? '{}'), true) ?: [];
        $this->audit->record('export.downloaded', $context->workspaceId, 'export_run', $exportId, null, ['project_id' => trim((string) $run->project_id)], $context->sub);

        return $this->storage->presignDownload((string) $run->file_key, (string) ($counts['name'] ?? 'project-export.'.($run->format === 'json' ? 'json' : 'csv')), 300);
    }

    /** @param  array<string, mixed>  $values */
    private function finish(WorkspaceContext $context, string $exportId, string $projectId, string $status, array $values, ?string $expiresAt): void
    {
        $this->scope->run(WorkspaceContext::scoped('system:export', (string) $context->workspaceId, 'owner'), function () use ($context, $exportId, $projectId, $status, $values, $expiresAt): void {
            $this->db->table('export_runs')->where('id', $exportId)->update([...$values, 'status' => $status, 'finished_at' => now(), 'updated_at' => now()]);
            $this->audit->record('export.'.$status, $context->workspaceId, 'export_run', $exportId, null, ['project_id' => $projectId], $context->sub);
            $this->outbox->record(new ExportFinished($status === 'done' ? 'ready' : 'failed', (string) $context->workspaceId, $exportId, $context->sub, '', $projectId, $expiresAt));
        });
    }
}

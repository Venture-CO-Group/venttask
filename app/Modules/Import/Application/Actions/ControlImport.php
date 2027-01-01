<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Collaboration\Domain\Contracts\CommentImports;
use App\Modules\Fields\Domain\Contracts\FieldImports;
use App\Modules\Files\Domain\Contracts\FileImports;
use App\Modules\Import\Application\Jobs\RunImportJob;
use App\Modules\Import\Domain\Events\ImportProgressed;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\Contracts\ProjectImports;
use App\Modules\Tasks\Domain\Contracts\TaskImports;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * Steps 3–6 (spec 11.2, 11.4): the choices, the start, a cancel while it runs, and the undo of a
 * finished run within 7 days — which removes everything the run created; what it only updated
 * stays as it is now.
 */
final class ControlImport
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectImports $projects,
        private readonly TaskImports $tasks,
        private readonly FieldImports $fields,
        private readonly CommentImports $comments,
        private readonly FileImports $files,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
    ) {}

    /** @param  array<string, mixed>  $mapping  people and fields (step 3) */
    public function map(WorkspaceContext $context, string $runId, array $mapping): void
    {
        $this->draft($context, $runId);
        $this->db->table('import_runs')->where('id', $runId)->update(['mapping' => json_encode($mapping, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
    }

    /** @param  array<string, mixed>  $options  completed, targets, visibility, dates, milestones, report by e-mail — step 4 */
    public function configure(WorkspaceContext $context, string $runId, array $options): void
    {
        $this->draft($context, $runId);
        foreach ((array) ($options['targets'] ?? []) as $target) {
            if (($target['mode'] ?? 'new') === 'existing' && (! is_string($target['project_id'] ?? null) || ! $this->projects->canImportInto($context, $target['project_id']))) {
                throw ValidationException::withMessages(['targets' => 'errors.import_target']); // only a project one administers
            }
        }
        $this->db->table('import_runs')->where('id', $runId)->update(['options' => json_encode($options, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
    }

    public function start(WorkspaceContext $context, string $runId): void
    {
        $this->draft($context, $runId);
        if (! $this->db->table('import_sources')->where('run_id', $runId)->where('status', 'ready')->exists()) {
            throw ValidationException::withMessages(['files' => 'errors.import_no_files']);
        }
        $this->db->table('import_runs')->where('id', $runId)->update(['status' => 'queued', 'updated_at' => now()]);
        $this->audit->record('import.started', $context->workspaceId, 'import_run', $runId, null, null, $context->sub);
        RunImportJob::dispatch((string) $context->workspaceId, $runId)->afterCommit();
    }

    public function cancel(WorkspaceContext $context, string $runId): void
    {
        $run = $this->find($context, $runId);
        if ($run->status === 'queued') {
            // It never starts, so it never reaches the end that forgets the token (ADR-0010): forget it here.
            $this->db->table('import_runs')->where('id', $runId)->update(['status' => 'cancelled', 'token_sealed' => null, 'token_sub' => null, 'finished_at' => now(), 'updated_at' => now()]);
        } elseif ($run->status === 'running') {
            $this->db->table('import_runs')->where('id', $runId)->update(['cancel_requested_at' => now(), 'updated_at' => now()]);
        } else {
            throw ValidationException::withMessages(['run' => 'errors.import_not_running']);
        }
    }

    /**
     * Tasks this run created that someone changed since (the undo dialog says so before it removes them).
     */
    public function changedSince(string $runId): int
    {
        $items = $this->db->table('import_items')->where('run_id', $runId)->where('entity_type', 'task')->where('action', 'created')->pluck('version', 'entity_id')->all();
        $now = $this->tasks->versions(array_map(fn ($id): string => trim((string) $id), array_keys($items)));
        $changed = 0;
        foreach ($items as $id => $version) {
            if (isset($now[trim((string) $id)]) && $now[trim((string) $id)] > (int) $version) {
                $changed++;
            }
        }

        return $changed;
    }

    /** @return array{tasks: int, projects: int} */
    public function undo(WorkspaceContext $context, string $runId): array
    {
        $run = $this->find($context, $runId);
        if (! in_array($run->status, ['done', 'cancelled', 'failed'], true) || $run->undo_until === null || strtotime((string) $run->undo_until) < now()->getTimestamp()) {
            throw ValidationException::withMessages(['run' => 'errors.import_undo_expired']);
        }
        $created = fn (string $type): array => array_map(fn ($id): string => trim((string) $id), $this->db->table('import_items')->where('run_id', $runId)->where('entity_type', $type)->where('action', 'created')->pluck('entity_id')->all());
        $tasks = $this->tasks->trash($context, $created('task'), $runId);
        $projects = $created('project');
        $this->projects->trash($context, $projects);
        $this->fields->remove($context, $created('label'), $created('field'));
        // What it added to tasks it did not create goes too: comments, files, project memberships.
        $this->comments->remove($context, $created('comment'));
        $this->files->remove($context, $created('file'));
        $this->tasks->unlink($context, $created('project_task'));
        $this->tasks->forgetTime($context, $created('time_entry')); // M6.4 T5: the time it logged
        $this->db->table('external_refs')->where('run_id', $runId)->delete();
        $this->db->table('import_pending_assignees')->where('run_id', $runId)->delete();
        $this->db->table('import_runs')->where('id', $runId)->update(['status' => 'undone', 'undone_at' => now(), 'updated_at' => now()]);
        $this->audit->record('import.undone', $context->workspaceId, 'import_run', $runId, null, ['tasks' => $tasks, 'projects' => count($projects)], $context->sub);
        $this->outbox->record(new ImportProgressed('undone', (string) $context->workspaceId, $runId, $context->sub));

        return ['tasks' => $tasks, 'projects' => count($projects)];
    }

    private function draft(WorkspaceContext $context, string $runId): object
    {
        $run = $this->find($context, $runId);
        if ($run->status !== 'draft') {
            throw ValidationException::withMessages(['run' => 'errors.import_not_draft']);
        }

        return $run;
    }

    private function find(WorkspaceContext $context, string $runId): object
    {
        ImportDrafts::requireImporter($context);

        return $this->db->table('import_runs')->where('id', $runId)->lockForUpdate()->first() ?? throw new ResourceNotFound;
    }
}

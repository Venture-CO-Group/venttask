<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\UndoConflict;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * The Undo of "Convert to" (rule 4): the type, the decision, the parent and every project place
 * as they were. Only while nobody changed the task since (409 otherwise); the role is asked again.
 */
final class UndoConvertTask implements Undoable
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly ConvertTask $convert,
        private readonly ProjectAccess $projects,
        private readonly ProjectSections $sections,
    ) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->writes->db->transaction(function () use ($payload, $context): void {
            [$task, $role] = $this->writes->find($context, (string) $payload['task_id']);
            $this->writes->requireEdit($role);
            if ($task->version !== (int) $payload['version_after']) {
                throw new UndoConflict;
            }
            /** @var array{type: string, approval_status: string|null, parent_id: string|null, root_id: string, position: string, recurrence: string|null, placements: list<array{project_id: string, section_id: string|null, position: string}>} $before */
            $before = $payload['before'];
            $now = $this->convert->snapshot($task);

            if ($before['parent_id'] !== $now['parent_id'] || $before['placements'] !== $now['placements']) {
                if ($before['parent_id'] !== null && ! Task::query()->whereKey($before['parent_id'])->exists()) {
                    throw new UndoConflict; // the old parent is gone meanwhile
                }
                foreach ($before['placements'] as $p) {
                    if (! ($this->projects->roleFor($context, $p['project_id'])?->canEditTasks() ?? false)) {
                        throw new UndoConflict;
                    }
                }
                ProjectTask::query()->where('task_id', $task->id)->delete();
                $task->parent_id = $before['parent_id'];
                $task->root_id = $before['root_id'];
                $task->position = $before['position'];
                $task->recurrence = $before['recurrence'];
                $task->save();
                $this->convert->reroot($task->id, $before['root_id']);
                foreach ($before['placements'] as $p) {
                    $this->writes->lockList('project:'.$p['project_id']);
                    $section = $p['section_id'] !== null && $this->sections->find($p['section_id']) !== null ? $p['section_id'] : null;
                    ProjectTask::query()->create(['workspace_id' => $context->workspaceId, 'project_id' => $p['project_id'], 'task_id' => $task->id, 'section_id' => $section, 'position' => $p['position']]);
                }
            }
            $task->type = $before['type'];
            $task->approval_status = $before['approval_status'];
            $task->version++;
            $task->save();
            $this->writes->record($context, 'converted', $task->id, ['type' => $now['type'], 'parent_id' => $now['parent_id']], ['type' => $before['type'], 'parent_id' => $before['parent_id'], 'project_id' => $before['placements'][0]['project_id'] ?? null]);
        });
    }
}

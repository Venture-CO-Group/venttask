<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\UndoConflict;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Carbon;

/**
 * One Undo for a bulk change (rule 4): every task back to exactly what the bulk changed — only
 * those fields, completion with its original time and person, the old section and position, or out
 * of the trash. All or nothing: if anyone changed one of the tasks since, nothing is undone (409),
 * so nobody's later work is overwritten silently. Permissions are checked again, per project.
 */
final class UndoBulkTasks implements Undoable
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly RestoreTask $restore,
        private readonly ProjectAccess $projects,
        private readonly ProjectSections $sections,
        private readonly TaskAssignees $assignees,
    ) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->writes->db->transaction(function () use ($payload, $context): void {
            foreach (array_reverse((array) $payload['items']) as $item) {
                $taskId = (string) $item['task_id'];
                if (isset($item['batch'])) {
                    $this->restore->handle($context, $taskId, (string) $item['batch']);

                    continue;
                }

                [$task, $role] = $this->writes->find($context, $taskId);
                if ($task->version !== (int) $item['version_after']) {
                    throw new UndoConflict;
                }
                $fields = (array) $item['fields'];
                $onlyCompletion = array_keys($fields) === ['completed_at', 'completed_by'] && ! isset($item['placement']);
                if ($onlyCompletion ? ! TaskAccess::canComplete($role, $task, $context) : ! $role->canEditTasks()) {
                    throw new Forbidden;
                }

                if (isset($item['placement']) && is_array($item['placement'])) {
                    $this->restorePlacement($context, $task->id, $item['placement'], $item['placement_after'] ?? null);
                }

                // ADR-0027: a bulk "assign" puts the whole list back (an older token: the primary only).
                $list = null;
                if (array_key_exists('assignees', $fields) || array_key_exists('assignee_sub', $fields)) {
                    $list = array_key_exists('assignees', $fields)
                        ? array_values(array_map('strval', (array) $fields['assignees']))
                        : TaskAssignees::withPrimary($task->assignees(), is_string($fields['assignee_sub']) ? $fields['assignee_sub'] : null);
                    unset($fields['assignees'], $fields['assignee_sub']);
                    // Rule 2: nobody comes back who may no longer be assigned here.
                    $list = $this->assignees->stillAssignable($context, $task, $list);
                }
                $before = $task->only(array_keys($fields));
                foreach ($fields as $field => $value) {
                    $task->{$field} = in_array($field, ['due_at', 'completed_at'], true) && $value !== null ? Carbon::parse((string) $value)->utc() : $value;
                }
                if ($list !== null && $list !== $task->assignees()) {
                    [$was, $now] = $this->assignees->put($task, $list);
                    $before = [...$before, 'assignee_sub' => $was[0] ?? null, 'assignees' => $was];
                    $fields = [...$fields, 'assignee_sub' => $now[0] ?? null, 'assignees' => $now];
                }
                if ($task->isDirty() || isset($fields['assignees'])) {
                    $task->version++;
                    $task->save();
                    $this->writes->record($context, 'updated', $task->id, $before, $fields);
                }
            }
        });
    }

    /** @param  array{project_id: string, section_id: string|null, position: string}  $placement */
    private function restorePlacement(WorkspaceContext $context, string $taskId, array $placement, ?string $positionAfter): void
    {
        $role = $this->projects->roleFor($context, (string) $placement['project_id']);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canEditTasks()) {
            throw new Forbidden;
        }
        $this->writes->lockList('project:'.$placement['project_id']);
        $row = ProjectTask::query()->where('task_id', $taskId)->where('project_id', (string) $placement['project_id'])->lockForUpdate()->first();
        if ($row === null || $row->position !== $positionAfter) {
            throw new UndoConflict;
        }
        // Its old section may be gone meanwhile: then it comes back without one.
        $sectionId = $placement['section_id'] !== null && $this->sections->find((string) $placement['section_id']) !== null ? (string) $placement['section_id'] : null;
        $row->section_id = $sectionId;
        $row->position = (string) $placement['position'];
        $row->save();
        $this->writes->record($context, 'moved', $taskId, null, ['project_id' => $placement['project_id'], 'section_id' => $sectionId, 'position' => $row->position]);
    }
}

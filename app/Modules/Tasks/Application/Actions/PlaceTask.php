<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Application\Support\Positions;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * Where a task sits (ADR-0004): move within / across sections of a project, reorder subtasks,
 * add to another project, remove from one. Every move writes one row; moving into a done column
 * completes the task, moving out of it reopens it (spec 4).
 */
final class PlaceTask
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly ProjectAccess $projects,
        private readonly CreateTask $create,
        private readonly ProjectSections $sections,
        private readonly UndoTokens $undo,
        private readonly SpawnNextOccurrence $recur,
    ) {}

    /** @param  array{project_id?: string|null, section_id?: string|null, after_id?: string|null, before_id?: string|null}  $to */
    public function move(WorkspaceContext $context, string $taskId, array $to): Task
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $to): Task {
            [$task, $role] = $this->writes->find($context, $taskId);
            $projectId = $to['project_id'] ?? null;

            if ($projectId === null) {
                // A subtask among its siblings.
                $this->writes->requireEdit($role);
                if ($task->parent_id === null) {
                    throw new ResourceNotFound;
                }
                $this->writes->lockList('subtasks:'.$task->parent_id);
                $task->position = Positions::place(
                    $this->writes->db->table('tasks')->where('parent_id', $task->parent_id)->where('id', '<>', $task->id),
                    $to['after_id'] ?? null, $to['before_id'] ?? null,
                );
                $task->save();
                $this->writes->record($context, 'moved', $task->id, null, ['position' => $task->position]);

                return $task;
            }

            $placement = ProjectTask::query()->where('task_id', $task->id)->where('project_id', $projectId)->lockForUpdate()->first();
            $projectRole = $this->projects->roleFor($context, $projectId);
            if ($placement === null || $projectRole === null) {
                throw new ResourceNotFound;
            }
            if (! $projectRole->canEditTasks()) {
                throw new Forbidden;
            }

            $sectionId = array_key_exists('section_id', $to) ? $this->create->sectionIn($context, $projectId, $to['section_id']) : $placement->section_id;
            $this->writes->lockList('project:'.$projectId);
            $before = ['section_id' => $placement->section_id, 'position' => $placement->position];
            $wasCompleted = $task->completed_at !== null;
            $placement->section_id = $sectionId;
            $placement->position = Positions::place(
                $this->writes->db->table('project_tasks')->where('project_id', $projectId)->where('section_id', $sectionId)->where('task_id', '<>', $task->id),
                $to['after_id'] ?? null, $to['before_id'] ?? null, 'task_id',
            );
            $placement->save();

            // Spec 4 / UI/UX 5.4: into the done column completes, out of it reopens.
            $intoDone = $sectionId !== null && ($this->sections->find($sectionId)['is_done_column'] ?? false);
            $fromDone = $before['section_id'] !== null && $before['section_id'] !== $sectionId
                && ($this->sections->find((string) $before['section_id'])['is_done_column'] ?? false);
            $completedNow = $intoDone && $task->completed_at === null;
            if ($completedNow) {
                $task->completed_at = now();
                $task->completed_by = $context->sub;
                $task->version++;
                $task->save();
            } elseif ($fromDone && ! $intoDone && $task->completed_at !== null) {
                $task->completed_at = null;
                $task->completed_by = null;
                $task->version++;
                $task->save();
            }

            $this->writes->record($context, 'moved', $task->id, $before + ['project_id' => $projectId, 'completed' => $wasCompleted], [
                'project_id' => $projectId, 'section_id' => $sectionId, 'position' => $placement->position, 'completed' => $task->completed_at !== null,
            ]);
            if ($completedNow) {
                $this->recur->handle($context, $task); // spec 8.4: completing by the done column repeats too
            }

            return $task;
        });
    }

    /** "Add to another project" (spec 4): the same task, its own section and position there. */
    public function addToProject(WorkspaceContext $context, string $taskId, string $projectId, ?string $sectionId): Task
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $projectId, $sectionId): Task {
            [$task, $role] = $this->writes->find($context, $taskId);
            $this->writes->requireEdit($role);
            if ($task->parent_id !== null) {
                throw TaskRules::subtaskInProject();
            }
            $projectRole = $this->projects->roleFor($context, $projectId);
            if ($projectRole === null) {
                throw new ResourceNotFound;
            }
            if (! $projectRole->canEditTasks()) {
                throw new Forbidden;
            }
            $sectionId = $this->create->sectionIn($context, $projectId, $sectionId);

            $this->writes->lockList('project:'.$projectId);
            if (! ProjectTask::query()->where('task_id', $task->id)->where('project_id', $projectId)->exists()) {
                ProjectTask::query()->create([
                    'workspace_id' => $context->workspaceId,
                    'project_id' => $projectId,
                    'task_id' => $task->id,
                    'section_id' => $sectionId,
                    'position' => Positions::place($this->writes->db->table('project_tasks')->where('project_id', $projectId)->where('section_id', $sectionId), null, null, 'task_id'),
                ]);
                $this->writes->record($context, 'project_added', $task->id, null, ['project_id' => $projectId, 'section_id' => $sectionId]);
            }

            return $task;
        });
    }

    /** @return array{0: Task, 1: IssuedUndo} the task, and an Undo that puts it back in its place */
    public function removeFromProject(WorkspaceContext $context, string $taskId, string $projectId): array
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $projectId): array {
            [$task] = $this->writes->find($context, $taskId);
            $placement = ProjectTask::query()->where('task_id', $task->id)->where('project_id', $projectId)->lockForUpdate()->first();
            $projectRole = $this->projects->roleFor($context, $projectId);
            if ($placement === null || $projectRole === null) {
                throw new ResourceNotFound;
            }
            if (! $projectRole->canEditTasks()) {
                throw new Forbidden;
            }
            // The task must stay in a live project this user can see; otherwise it would vanish from
            // every view they have (and a project they cannot see is not revealed either way).
            $others = ProjectTask::query()->where('task_id', $task->id)->where('project_id', '<>', $projectId)->pluck('project_id')->map(fn ($id): string => (string) $id)->all();
            if ($this->projects->rolesFor($context, $others) === []) {
                throw TaskRules::lastProject();
            }

            $snapshot = ['task_id' => $task->id, 'project_id' => $projectId, 'section_id' => $placement->section_id, 'position' => $placement->position];
            $placement->delete();
            $this->writes->record($context, 'project_removed', $task->id, $snapshot, null);

            return [$task, $this->undo->issue(RestorePlacement::class, $snapshot)];
        });
    }

    /** @param  array{task_id: string, project_id: string, section_id: string|null, position: string}  $snapshot */
    public function restorePlacement(WorkspaceContext $context, array $snapshot): Task
    {
        return $this->writes->db->transaction(function () use ($context, $snapshot): Task {
            [$task, $role] = $this->writes->find($context, $snapshot['task_id']);
            $this->writes->requireEdit($role);
            $projectRole = $this->projects->roleFor($context, $snapshot['project_id']);
            if ($projectRole === null) {
                throw new ResourceNotFound;
            }
            if (! $projectRole->canEditTasks()) {
                throw new Forbidden;
            }

            $this->writes->lockList('project:'.$snapshot['project_id']);
            if (! ProjectTask::query()->where('task_id', $task->id)->where('project_id', $snapshot['project_id'])->exists()) {
                // Its section may have been deleted meanwhile: then it comes back without one.
                $sectionId = $snapshot['section_id'] !== null && $this->sections->find($snapshot['section_id']) !== null ? $snapshot['section_id'] : null;
                ProjectTask::query()->create([
                    'workspace_id' => $context->workspaceId, 'project_id' => $snapshot['project_id'], 'task_id' => $task->id,
                    'section_id' => $sectionId, 'position' => $snapshot['position'],
                ]);
                $this->writes->record($context, 'project_added', $task->id, null, ['project_id' => $snapshot['project_id'], 'section_id' => $sectionId]);
            }

            return $task;
        });
    }
}

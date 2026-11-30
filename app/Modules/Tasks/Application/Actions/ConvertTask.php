<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Application\Support\Positions;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Validation\ValidationException;

/**
 * spec 23.2 "Convert to": task ↔ milestone ↔ approval, and a task ↔ subtask (with a parent from the
 * same project). If-Match (rule 7); one Undo puts back exactly what it changed (rule 4).
 *
 * A subtask's "task" makes it a top-level task in its root's project (its root's section there),
 * a private root's subtask a private task. A task put under a parent leaves its projects — a
 * subtask lives under its parent — and so does its subtree (root_id follows).
 */
final class ConvertTask
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly TaskView $view,
        private readonly CreateTask $create,
        private readonly UndoTokens $undo,
    ) {}

    /** @return array{0: Task, 1: IssuedUndo} */
    public function handle(WorkspaceContext $context, string $taskId, int $expectedVersion, string $to, ?string $parentId): array
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $expectedVersion, $to, $parentId): array {
            [$task, $role] = $this->writes->find($context, $taskId);
            $this->writes->requireEdit($role);
            if ($task->version !== $expectedVersion) {
                throw new VersionConflict($this->view->of($task, $role, $context), $task->version);
            }
            $before = $this->snapshot($task);

            if ($to === 'subtask') {
                if ($parentId === null) {
                    throw ValidationException::withMessages(['parent_id' => 'validation.required']);
                }
                $this->underParent($context, $task, $parentId);
            } else {
                if ($task->parent_id !== null && $to === 'task') {
                    $this->toTopLevel($context, $task);
                }
                $task->type = $to;
                // A decision belongs to an approval; becoming one again starts a new request.
                $task->approval_status = $to === 'approval' ? ($task->approval_status ?? 'pending') : null;
            }

            $task->version++;
            $task->save();
            $after = $this->snapshot($task->refresh());
            $this->writes->record($context, 'converted', $task->id,
                ['type' => $before['type'], 'parent_id' => $before['parent_id'], 'project_id' => $before['placements'][0]['project_id'] ?? null],
                ['type' => $after['type'], 'parent_id' => $after['parent_id']]);

            return [$task, $this->undo->issue(UndoConvertTask::class, ['task_id' => $task->id, 'version_after' => $task->version, 'before' => $before])];
        });
    }

    /**
     * What a conversion may change, as it is now.
     *
     * @return array{type: string, approval_status: string|null, parent_id: string|null, root_id: string, position: string, recurrence: string|null, placements: list<array{project_id: string, section_id: string|null, position: string}>}
     */
    public function snapshot(Task $task): array
    {
        return [
            'type' => $task->type,
            'approval_status' => $task->approval_status,
            'parent_id' => $task->parent_id,
            'root_id' => $task->root_id,
            'position' => $task->position,
            'recurrence' => $task->recurrence,
            'placements' => ProjectTask::query()->where('task_id', $task->id)->orderBy('created_at')->orderBy('id')->get(['project_id', 'section_id', 'position'])
                ->map(fn (ProjectTask $p): array => ['project_id' => (string) $p->project_id, 'section_id' => $p->section_id === null ? null : (string) $p->section_id, 'position' => (string) $p->position])->all(),
        ];
    }

    /** Every task in the subtree under (and including) $taskId gets this root (trashed ones too). */
    public function reroot(string $taskId, string $rootId): void
    {
        $this->writes->db->update(
            'with recursive tree as (select id from tasks where id = ? union all select t.id from tasks t join tree on t.parent_id = tree.id)
             update tasks set root_id = ? where id in (select id from tree)',
            [$taskId, $rootId],
        );
    }

    private function underParent(WorkspaceContext $context, Task $task, string $parentId): void
    {
        $parent = Task::query()->whereKey($parentId)->first();
        $parentRole = $parent === null ? null : $this->writes->access->roleFor($context, $parent);
        if ($parent === null || $parentRole === null) {
            throw new ResourceNotFound;
        }
        if (! $parentRole->canEditTasks()) {
            throw new Forbidden;
        }
        if ($this->inSubtree($task->id, $parent->id)) {
            throw TaskRules::parentInSubtree();
        }
        // Who sees it must not change: the parent's tree lives in one of this task's projects.
        $mine = $this->create->projectsOfRoot($task->root_id);
        $theirs = $this->create->projectsOfRoot($parent->root_id);
        $shared = $mine === [] && $theirs === []
            ? Task::query()->whereKey($task->root_id)->value('created_by') === Task::query()->whereKey($parent->root_id)->value('created_by')
            : array_intersect($mine, $theirs) !== [];
        if (! $shared) {
            throw TaskRules::parentNotShared();
        }

        ProjectTask::query()->where('task_id', $task->id)->delete();
        $this->writes->lockList('subtasks:'.$parent->id);
        $task->position = Positions::place($this->writes->db->table('tasks')->where('parent_id', $parent->id)->where('id', '<>', $task->id), null, null);
        $task->parent_id = $parent->id;
        $task->root_id = $parent->root_id;
        $task->recurrence = null; // only a top-level task repeats (spec 8.4)
        $task->save();
        $this->reroot($task->id, $parent->root_id);
    }

    private function toTopLevel(WorkspaceContext $context, Task $task): void
    {
        $rootPlacement = ProjectTask::query()->where('task_id', $task->root_id)->orderBy('created_at')->orderBy('id')->first();
        $task->parent_id = null;
        $task->root_id = $task->id;
        if ($rootPlacement === null) {
            // A private root's subtask: a private task of its creator's list.
            $this->writes->lockList('private:'.$task->created_by);
            $task->position = Positions::place($this->writes->db->table('tasks')->whereNull('parent_id')->where('created_by', $task->created_by), null, null);
        }
        $task->save();
        $this->reroot($task->id, $task->id);
        if ($rootPlacement !== null) {
            $projectId = (string) $rootPlacement->project_id;
            $this->writes->lockList('project:'.$projectId);
            ProjectTask::query()->create([
                'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'task_id' => $task->id, 'section_id' => $rootPlacement->section_id,
                'position' => Positions::place($this->writes->db->table('project_tasks')->where('project_id', $projectId)->where('section_id', $rootPlacement->section_id), null, null, 'task_id'),
            ]);
        }
    }

    private function inSubtree(string $rootId, string $candidate): bool
    {
        return $this->writes->db->selectOne(
            'with recursive tree as (select id from tasks where id = ? union all select t.id from tasks t join tree on t.parent_id = tree.id)
             select exists(select 1 from tree where id = ?) as found',
            [$rootId, $candidate],
        )->found ?? false;
    }
}

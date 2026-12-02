<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Application\Support\Positions;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Tasks\Application\Queries\TaskDates;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tasks\Domain\TaskType;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Str;

/**
 * A new task (spec 8.1): in a project (and section), under a parent (subtask), or private (neither).
 * Placed with one write (ADR-0004): at the end, or after / before a sibling.
 */
final class CreateTask
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly ProjectAccess $projects,
        private readonly ProjectSections $sections,
        private readonly TaskDates $dates,
        private readonly TaskAssignees $assignees,
    ) {}

    /** @param  array<string, mixed>  $data  validated StoreTaskRequest */
    public function handle(WorkspaceContext $context, array $data): Task
    {
        return $this->writes->db->transaction(function () use ($context, $data): Task {
            $id = (string) Str::ulid();
            $parentId = $data['parent_id'] ?? null;
            $projectId = $data['project_id'] ?? null;

            if ($parentId !== null) {
                [$parent, $role] = $this->writes->find($context, (string) $parentId);
                $this->writes->requireEdit($role);
                $rootId = $parent->root_id;
                $this->writes->lockList('subtasks:'.$parent->id);
                // Trashed siblings keep their keys: a restored one must not collide with a new one.
                $position = Positions::place($this->writes->db->table('tasks')->where('parent_id', $parent->id), $data['after_id'] ?? null, $data['before_id'] ?? null);
            } else {
                $rootId = $id;
                $this->writes->lockList('private:'.$context->sub);
                $position = Positions::place($this->writes->db->table('tasks')->whereNull('parent_id')->where('created_by', $context->sub), null, null);
            }

            $sectionId = null;
            if ($projectId !== null) {
                $role = $this->projects->roleFor($context, (string) $projectId);
                if ($role === null) {
                    throw new ResourceNotFound;
                }
                if (! $role->canEditTasks()) {
                    throw new Forbidden;
                }
                $sectionId = $this->sectionIn($context, (string) $projectId, $data['section_id'] ?? null);
            }
            $this->dates->check($context->sub, $data['start_on'] ?? null, $data['due_on'] ?? null, $data['due_at'] ?? null);
            // After the permission checks: membership of an account is not probed by the refused.
            // M7.2a: a whole list (a duplicate, a copy), or the one assignee of the /v1 create.
            $assignees = array_key_exists('assignees', $data) && is_array($data['assignees'])
                ? array_values(array_unique(array_map('strval', $data['assignees'])))
                : array_values(array_filter([isset($data['assignee_sub']) ? (string) $data['assignee_sub'] : null]));
            if (count($assignees) > TaskAssignees::MAX) {
                throw TaskRules::tooManyAssignees();
            }
            $this->assignees->check($context, $assignees, $projectId !== null ? [(string) $projectId] : $this->projectsOfRoot($rootId));

            $task = Task::query()->create([
                'id' => $id,
                'workspace_id' => $context->workspaceId,
                'parent_id' => $parentId,
                'root_id' => $rootId,
                'title' => $data['title'],
                'type' => $type = (string) ($data['type'] ?? 'task'),
                'approval_status' => TaskType::initialStatus($type),
                'follow_up_of' => $data['follow_up_of'] ?? null,
                'assignee_sub' => $assignees[0] ?? null,
                'priority' => $data['priority'] ?? 'none',
                'start_on' => $data['start_on'] ?? null,
                'due_on' => $data['due_on'] ?? null,
                'due_at' => $data['due_at'] ?? null,
                'position' => $position,
                'created_by' => $context->sub,
            ]);

            $this->assignees->seed((string) $context->workspaceId, [$task->id => $assignees]);
            $task->rememberAssignees($assignees);

            if ($projectId !== null) {
                $this->writes->lockList('project:'.$projectId);
                ProjectTask::query()->create([
                    'workspace_id' => $context->workspaceId,
                    'project_id' => $projectId,
                    'task_id' => $task->id,
                    'section_id' => $sectionId,
                    'position' => Positions::place(
                        $this->writes->db->table('project_tasks')->where('project_id', $projectId)->where('section_id', $sectionId),
                        $data['after_id'] ?? null, $data['before_id'] ?? null, 'task_id',
                    ),
                ]);
            }

            $this->writes->record($context, 'created', $task->id, null, ['title' => $task->title, 'project_id' => $projectId, 'parent_id' => $parentId, 'assignee_sub' => $task->assignee_sub, 'assignees' => $assignees, ...($type !== 'task' ? ['type' => $type] : [])]);

            return $task->refresh();
        });
    }

    public function sectionIn(WorkspaceContext $context, string $projectId, mixed $sectionId): ?string
    {
        if ($sectionId === null) {
            return null;
        }
        $section = $this->sections->find((string) $sectionId);
        // A section of a project this user cannot see does not exist for them (404, not 422).
        if ($section === null || ($section['project_id'] !== $projectId && $this->projects->roleFor($context, $section['project_id']) === null)) {
            throw new ResourceNotFound;
        }
        if ($section['project_id'] !== $projectId) {
            throw TaskRules::sectionOutsideProject();
        }

        return $section['id'];
    }

    /**
     * One assignee (TaskAssignees::check). The assignee must be a workspace member and see at least one of the task's projects (a task
     * in projects they cannot see would reach them through My Day / Inbox later). A private task
     * may be given to any member: assigning it is what shares it with them.
     *
     * @param  list<string>  $projectIds  the projects of the task's root ([] = private task)
     */
    public function checkAssignee(WorkspaceContext $context, mixed $sub, array $projectIds): void
    {
        if ($sub === null) {
            return;
        }
        $this->assignees->check($context, [(string) $sub], $projectIds);
    }

    /** @return list<string> */
    public function projectsOfRoot(string $rootId): array
    {
        return array_map('strval', $this->writes->db->table('project_tasks')->where('task_id', $rootId)->pluck('project_id')->all());
    }
}

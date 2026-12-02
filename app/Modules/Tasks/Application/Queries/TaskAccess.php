<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Task visibility (ADR-0003): a task follows its root (top-level ancestor).
 * - The root is in projects: visible when one of them is visible; the strongest project role wins.
 * - The root is in no project: a private task — its creator (editor rights) and its assignees
 *   (any of them, ADR-0027; may complete it) only; workspace admins do not see others' private tasks (spec 4).
 */
final class TaskAccess
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
    ) {}

    /** @return array{0: string, 1: list<string>} SQL condition "task {$alias} is visible" + bindings */
    public function visibleSql(WorkspaceContext $context, string $alias = 'tasks'): array
    {
        [$projectSql, $projectBindings] = $this->projects->visibleSql($context, 'vp');

        return [
            "(exists (select 1 from project_tasks vpt join projects vp on vp.id = vpt.project_id where vpt.task_id = {$alias}.root_id and {$projectSql})
              or (not exists (select 1 from project_tasks vpt2 where vpt2.task_id = {$alias}.root_id)
                  and (exists (select 1 from tasks vr where vr.id = {$alias}.root_id and vr.created_by = ?)
                       or exists (select 1 from task_assignees va where va.task_id = {$alias}.root_id and va.sub = ?))))",
            [...$projectBindings, $context->sub, $context->sub],
        ];
    }

    /** The user's role on the task, or null when they cannot see it (→ 404). */
    public function roleFor(WorkspaceContext $context, Task $task): ?ProjectRole
    {
        $root = $task->root_id === $task->id
            ? $task
            : Task::withTrashed()->whereKey($task->root_id)->first(['id', 'created_by', 'assignee_sub']);
        if ($root === null) {
            return null;
        }

        $projectIds = $this->db->table('project_tasks')->where('task_id', $root->id)->pluck('project_id')->all();
        if ($projectIds !== []) {
            $best = null;
            foreach ($this->projects->rolesFor($context, array_map('strval', $projectIds)) as $role) {
                $best = ProjectRole::strongest($best, $role);
            }

            return $best;
        }

        if ($context->sub === $root->created_by) {
            return ProjectRole::Editor;
        }

        return in_array($context->sub, $root->assignees(), true) ? ProjectRole::Commenter : null;
    }

    /**
     * The person's role on a task by its id; null when it does not exist or is not visible to them
     * (404). roleFor is the whole visibility rule for $context, so the request-bound visibility
     * scope is not applied here — this also answers for someone else (e.g. a notification's
     * recipient) and outside a request (queue workers).
     */
    public function roleForId(WorkspaceContext $context, string $taskId): ?ProjectRole
    {
        $task = Task::query()->withoutGlobalScope('visible')->whereKey($taskId)->first();

        return $task === null ? null : $this->roleFor($context, $task);
    }

    /** Complete / reopen: editors, and a commenter on a task assigned to them — as any of its assignees (spec 5.2, ADR-0027). */
    public static function canComplete(?ProjectRole $role, Task $task, WorkspaceContext $context): bool
    {
        return ($role?->canEditTasks() ?? false)
            || ($role === ProjectRole::Commenter && in_array($context->sub, $task->assignees(), true));
    }

    /**
     * Of these task ids, the ones $context may see right now (not in the trash) — the server-side
     * check after a search, whatever the index said.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function visibleIds(WorkspaceContext $context, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        [$sql, $bindings] = $this->visibleSql($context, 't');

        return array_map(fn (object $r): string => trim((string) $r->id), $this->db->select(
            "select t.id from tasks t where t.workspace_id = ? and t.id = any(?::char(26)[]) and t.deleted_at is null and {$sql}",
            [$context->workspaceId, '{'.implode(',', $ids).'}', ...$bindings],
        ));
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * ADR-0027: the ONE writer of a task's assignee list — the `task_assignees` rows and their mirror,
 * `tasks.assignee_sub` (= position 0, null exactly when the list is empty). Every other write goes
 * through here (tests/Architecture/AssigneeWritesTest); callers own the transaction, the version
 * step, the audit and the outbox (TaskWrites::record).
 */
final class TaskAssignees
{
    /** Owner decision 2026-12-02 (H74 (2)): at most 20 assignees on one task. */
    public const MAX = 20;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly MembershipRole $members,
        private readonly ProjectAccess $projects,
    ) {}

    /**
     * The list with $primary as its first entry, everything else kept (the /v1 `assignee_sub` write,
     * bulk assign, follow-up): the old primary is replaced; a primary already in the list moves to
     * the front; null takes the primary away and the next one steps up.
     *
     * @param  list<string>  $list
     * @return list<string>
     */
    public static function withPrimary(array $list, ?string $primary): array
    {
        $rest = array_slice($list, 1);
        if ($primary === null) {
            return array_values($rest);
        }

        return array_values(array_unique([$primary, ...array_filter($rest, fn (string $s): bool => $s !== $primary)]));
    }

    /**
     * Each one must be a workspace member and — for a task in projects — see one of them: in a private
     * project, only its members (rule 2). A private task may be given to any member: assigning it is
     * what shares it with them.
     *
     * @param  list<string>  $subs
     * @param  list<string>  $projectIds  the projects of the task's root ([] = a private task)
     */
    public function check(WorkspaceContext $context, array $subs, array $projectIds): void
    {
        foreach ($subs as $sub) {
            $role = $this->members->of($sub, (string) $context->workspaceId);
            if ($role === null) {
                throw TaskRules::notAMember();
            }
            if ($projectIds !== [] && $this->projects->rolesFor(WorkspaceContext::scoped($sub, (string) $context->workspaceId, $role), $projectIds) === []) {
                throw TaskRules::assigneeCannotSee();
            }
        }
    }

    /**
     * M7.13 (ADR-0026): of these accounts, the ones who may be assigned here — the rule of check(),
     * without failing on the others (a task copied in from another workspace keeps only them).
     *
     * @param  list<string>  $subs
     * @param  list<string>  $projectIds
     * @return list<string>
     */
    public function assignable(WorkspaceContext $context, array $subs, array $projectIds): array
    {
        return array_values(array_filter($subs, function (string $sub) use ($context, $projectIds): bool {
            try {
                $this->check($context, [$sub], $projectIds);

                return true;
            } catch (TaskRules) {
                return false;
            }
        }));
    }

    /**
     * A list put back (an Undo): whoever is not on the task now and may no longer be assigned to it
     * (left the workspace, or the private project) is left out instead of failing the whole Undo.
     *
     * @param  list<string>  $subs
     * @return list<string>
     */
    public function stillAssignable(WorkspaceContext $context, Task $task, array $subs): array
    {
        $current = $task->assignees();
        $projectIds = array_map('strval', $this->db->table('project_tasks')->where('task_id', $task->root_id)->pluck('project_id')->all());

        return array_values(array_filter($subs, function (string $sub) use ($context, $current, $projectIds): bool {
            if (in_array($sub, $current, true)) {
                return true;
            }
            try {
                $this->check($context, [$sub], $projectIds);

                return true;
            } catch (TaskRules) {
                return false;
            }
        }));
    }

    /**
     * Writes the task's whole ordered list and sets the model's `assignee_sub`; the caller saves the
     * task (version + 1) in the same transaction.
     *
     * @param  list<string>  $subs
     * @return array{0: list<string>, 1: list<string>} the list before and after
     */
    public function put(Task $task, array $subs): array
    {
        $before = $task->assignees();
        $after = self::normalise($subs);
        if ($after !== $before) {
            $this->rows((string) $task->workspace_id, (string) $task->id, $after);
        }
        $task->assignee_sub = $after[0] ?? null;
        $task->rememberAssignees($after);

        return [$before, $after];
    }

    /**
     * For a writer without the model at hand (member handover, erasure, import): the rows and the
     * mirror column in one go, the version stepped. The caller records the change.
     *
     * @param  list<string>  $subs
     */
    public function putRow(string $workspaceId, string $taskId, array $subs, bool $stepVersion = true): void
    {
        $subs = self::normalise($subs);
        $this->rows($workspaceId, $taskId, $subs);
        $this->db->table('tasks')->where('id', $taskId)->update([
            'assignee_sub' => $subs[0] ?? null, 'updated_at' => now(),
            // A writer that already stepped the version in this change (an import re-run) passes false.
            ...($stepVersion ? ['version' => $this->db->raw('version + 1')] : []),
        ]);
    }

    /**
     * @return list<string> one task's list, read without the model
     */
    public function listOf(string $taskId): array
    {
        return array_map('strval', $this->db->table('task_assignees')->where('task_id', $taskId)->orderBy('position')->pluck('sub')->all());
    }

    /**
     * New tasks written with a plain insert (templates, import, recurrence): their lists. The insert
     * itself set `assignee_sub` to each list's first entry.
     *
     * @param  array<string, list<string>>  $lists  task id → ordered subs
     */
    public function seed(string $workspaceId, array $lists): void
    {
        $rows = [];
        foreach ($lists as $taskId => $subs) {
            foreach (self::normalise($subs) as $position => $sub) {
                $rows[] = ['workspace_id' => $workspaceId, 'task_id' => (string) $taskId, 'sub' => $sub, 'position' => $position, 'created_at' => now()];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            $this->db->table('task_assignees')->insert($chunk);
        }
    }

    /**
     * @param  list<string>  $subs
     * @return list<string>
     */
    private static function normalise(array $subs): array
    {
        return array_slice(array_values(array_unique(array_map('strval', $subs))), 0, self::MAX);
    }

    /** @param  list<string>  $subs */
    private function rows(string $workspaceId, string $taskId, array $subs): void
    {
        $db = $this->db;
        // The whole list is rewritten: positions stay dense and (task, position) unique.
        $db->table('task_assignees')->where('task_id', $taskId)->delete();
        $rows = [];
        foreach ($subs as $position => $sub) {
            $rows[] = ['workspace_id' => $workspaceId, 'task_id' => $taskId, 'sub' => $sub, 'position' => $position, 'created_at' => now()];
        }
        if ($rows !== []) {
            $db->table('task_assignees')->insert($rows);
        }
    }
}

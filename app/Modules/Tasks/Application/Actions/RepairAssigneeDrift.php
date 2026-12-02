<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * ADR-0027, nightly (tasks:check-assignees): `tasks.assignee_sub` must equal position 0 of
 * `task_assignees`. A task the previous release changed between the deploy steps knows only its
 * mirror: the old code meant "replace the primary", so the list gets exactly that
 * (TaskAssignees::withPrimary — the one taken off loses access to a private task, rule 2). Each
 * repair is a task write: per workspace in its scope, through TaskAssignees (version + 1), audited
 * (`task.assignees_repaired`, system actor) and announced through the outbox (search readers,
 * realtime); nobody is notified.
 */
final class RepairAssigneeDrift
{
    public const ACTOR = 'system:assignees';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAssignees $assignees,
        private readonly WorkspaceScope $scope,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  ConnectionInterface  $finder  the connection that finds the drift (the owner one, every workspace)
     * @return int how many tasks were repaired
     */
    public function handle(ConnectionInterface $finder, int $limit = 5000): int
    {
        $drifted = $finder->select(
            'select t.id, t.workspace_id from tasks t
              where t.assignee_sub is distinct from (select a.sub from task_assignees a where a.task_id = t.id and a.position = 0)
              order by t.workspace_id, t.id limit ?',
            [$limit],
        );
        $byWorkspace = [];
        foreach ($drifted as $row) {
            $byWorkspace[trim((string) $row->workspace_id)][] = trim((string) $row->id);
        }
        $repaired = 0;
        foreach ($byWorkspace as $workspaceId => $taskIds) {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner'), function () use ($workspaceId, $taskIds, &$repaired): void {
                $this->db->transaction(function () use ($workspaceId, $taskIds, &$repaired): void {
                    foreach ($taskIds as $taskId) {
                        $task = $this->db->table('tasks')->where('id', $taskId)->lockForUpdate()->first(['assignee_sub']);
                        $before = $this->assignees->listOf($taskId);
                        $mirror = $task?->assignee_sub === null ? null : (string) $task->assignee_sub;
                        if ($task === null || ($before[0] ?? null) === $mirror) {
                            continue; // gone, or fixed since it was found
                        }
                        $after = TaskAssignees::withPrimary($before, $mirror);
                        $this->assignees->putRow($workspaceId, $taskId, $after);
                        $this->audit->record('task.assignees_repaired', $workspaceId, 'task', $taskId,
                            ['assignee_sub' => $mirror, 'assignees' => $before], ['assignee_sub' => $after[0] ?? null, 'assignees' => $after], self::ACTOR);
                        $removed = array_values(array_diff($before, $after));
                        $this->outbox->record(new TaskChanged('updated', $workspaceId, $taskId, self::ACTOR, '', [], $removed,
                            ['assignee_sub', 'assignees'], ['assignee_sub' => $after[0] ?? null, 'assignees' => $after, 'assignees_added' => []]));
                        $repaired++;
                    }
                });
            });
        }

        return $repaired;
    }
}

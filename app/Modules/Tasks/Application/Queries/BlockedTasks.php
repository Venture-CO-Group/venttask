<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** Which of these tasks still wait on an unfinished task (the clock mark on a row or card). */
final class BlockedTasks
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @param  list<string>  $taskIds
     * @return array<string, true>
     */
    public function among(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        // Two key lookups, no join for the planner to get wrong: the dependencies of these tasks (for
        // most boards: none — and that is the whole cost), then which of their blockers are still open.
        $pairs = $this->db->table('task_dependencies')->whereIn('task_id', $taskIds)->get(['task_id', 'blocker_id']);
        if ($pairs->isEmpty()) {
            return [];
        }
        $open = $this->db->table('tasks')->whereIn('id', $pairs->pluck('blocker_id')->unique()->values()->all())
            ->whereNull('completed_at')->whereNull('deleted_at')->pluck('id')->map(fn ($id): string => trim((string) $id))->flip();
        $blocked = [];
        foreach ($pairs as $pair) {
            if ($open->has(trim((string) $pair->blocker_id))) {
                $blocked[trim((string) $pair->task_id)] = true;
            }
        }

        return $blocked;
    }

    /**
     * M7.5 (the Timeline's arrows): each task's blockers that are themselves placed in this project and
     * not deleted — so the board never names a task it does not show (another project, a private task:
     * rule 2). One query, whatever the number of tasks or dependencies (no N+1).
     *
     * @param  list<string>  $taskIds
     * @return array<string, list<string>>
     */
    public function withinProject(array $taskIds, string $projectId): array
    {
        if ($taskIds === []) {
            return [];
        }
        $rows = $this->db->select(
            'select d.task_id, d.blocker_id from task_dependencies d
               join project_tasks pt on pt.task_id = d.blocker_id and pt.project_id = ?
               join tasks b on b.id = d.blocker_id and b.deleted_at is null
              where d.task_id = any(?::char(26)[])
              order by d.task_id, d.blocker_id',
            [$projectId, '{'.implode(',', $taskIds).'}'],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[trim((string) $row->task_id)][] = trim((string) $row->blocker_id);
        }

        return $out;
    }
}

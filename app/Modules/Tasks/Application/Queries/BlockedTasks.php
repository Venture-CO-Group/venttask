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
        // From the (few) dependencies outwards: the task list is never scanned for a board without any.
        $rows = $this->db->select(
            'select distinct d.task_id from task_dependencies d
             where d.task_id = any(?::char(26)[])
               and exists (select 1 from tasks b where b.id = d.blocker_id and b.completed_at is null and b.deleted_at is null)',
            ['{'.implode(',', $taskIds).'}'],
        );
        $blocked = [];
        foreach ($rows as $row) {
            $blocked[trim((string) $row->task_id)] = true;
        }

        return $blocked;
    }
}

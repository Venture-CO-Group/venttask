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
        $rows = $this->db->table('task_dependencies as d')->join('tasks as b', 'b.id', '=', 'd.blocker_id')
            ->whereIn('d.task_id', $taskIds)->whereNull('b.completed_at')->whereNull('b.deleted_at')->distinct()->pluck('d.task_id');

        $blocked = [];
        foreach ($rows as $id) {
            $blocked[trim((string) $id)] = true;
        }

        return $blocked;
    }
}

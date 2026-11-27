<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** Live comments per task (the counter on cards and rows, spec 7.3). */
final class CommentCounts
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @param  list<string>  $taskIds
     * @return array<string, int>
     */
    public function forTasks(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        return $this->db->table('comments')->whereIn('task_id', $taskIds)->whereNull('deleted_at')
            ->groupBy('task_id')->selectRaw('task_id, count(*) as n')->pluck('n', 'task_id')
            ->mapWithKeys(fn ($n, $id): array => [(string) $id => (int) $n])->all();
    }
}

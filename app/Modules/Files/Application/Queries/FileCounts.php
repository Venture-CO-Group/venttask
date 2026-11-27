<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** Attached files per task (the paperclip on cards and rows). */
final class FileCounts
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

        return $this->db->table('files')->whereIn('task_id', $taskIds)->where('upload_status', 'complete')->whereNull('deleted_at')
            ->groupBy('task_id')->selectRaw('task_id, count(*) as n')->pluck('n', 'task_id')
            ->mapWithKeys(fn ($n, $id): array => [(string) $id => (int) $n])->all();
    }
}

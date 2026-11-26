<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** Open top-level tasks per project (the sidebar counter). The caller passes visible projects only. */
final class OpenTaskCounts
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @param  list<string>  $projectIds
     * @return array<string, int>
     */
    public function forProjects(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        return $this->db->table('project_tasks as pt')
            ->join('tasks as t', 't.id', '=', 'pt.task_id')
            ->whereIn('pt.project_id', $projectIds)
            ->whereNull('t.deleted_at')->whereNull('t.completed_at')
            ->groupBy('pt.project_id')
            ->selectRaw('pt.project_id, count(*) as open')
            ->pluck('open', 'project_id')
            ->map(fn ($n): int => (int) $n)
            ->all();
    }
}

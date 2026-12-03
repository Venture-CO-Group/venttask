<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** Which tasks belong where — for other modules that keep data per task (labels, field values). */
final class TaskIds
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * Live tasks (and their subtasks) whose root is in the project — inside the workspace scope.
     *
     * @return list<string>
     */
    public function inProject(string $projectId): array
    {
        return $this->db->table('tasks')->whereNull('deleted_at')
            ->whereIn('root_id', fn ($q) => $q->select('task_id')->from('project_tasks')->where('project_id', $projectId))
            ->limit(50000)->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
    }

    /**
     * The projects a task (its root) is in.
     *
     * @return list<string>
     */
    public function projectsOf(string $taskId): array
    {
        return $this->db->table('project_tasks')->where('task_id', fn ($q) => $q->select('root_id')->from('tasks')->where('id', $taskId))
            ->pluck('project_id')->map(fn ($id): string => trim((string) $id))->all();
    }

    /**
     * M7.11: the task and every task under it (its subtasks, at any depth; trash included) — their
     * visibility follows it. Inside the workspace scope; at most 5000.
     *
     * @return list<string>
     */
    public function subtree(string $taskId): array
    {
        return array_map(fn (object $row): string => trim((string) $row->id), $this->db->select(
            'with recursive t(id, depth) as (select id, 0 from tasks where id = ? union all select c.id, t.depth + 1 from tasks c join t on c.parent_id = t.id where t.depth < 32) select id from t limit 5000',
            [$taskId],
        ));
    }

    /**
     * M7.10: which of these ids are tasks that still exist (in the trash too) — inside the workspace scope.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function existing(array $ids): array
    {
        return $ids === [] ? [] : $this->db->table('tasks')->whereIn('id', $ids)->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
    }
}

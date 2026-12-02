<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * Who should hear about a change of a task (realtime, M1.5): the projects it sits in (through its
 * root task, trash included — a deleted task must disappear from the board) and the people it is
 * personal to — its assignee and whoever has it on their My Day. Call inside the task's
 * workspace scope (RLS).
 */
final class TaskAudience
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return array{project_ids: list<string>, subs: list<string>} */
    public function of(string $taskId): array
    {
        $task = $this->db->selectOne('select root_id, assignee_sub from tasks where id = ?', [$taskId]);
        if ($task === null) {
            return ['project_ids' => [], 'subs' => []];
        }
        $projects = $this->db->table('project_tasks')->where('task_id', $task->root_id ?? $taskId)->pluck('project_id')->map(fn ($id): string => (string) $id)->all();
        $planners = $this->db->table('my_day_entries')->where('task_id', $taskId)->pluck('sub')->map(fn ($sub): string => (string) $sub)->all();

        return [
            'project_ids' => array_values(array_unique($projects)),
            // ADR-0027: every assignee (whoever was taken off is in the event's former subs).
            'subs' => array_values(array_unique(array_filter([...$planners, is_string($task->assignee_sub) ? $task->assignee_sub : null,
                ...$this->db->table('task_assignees')->where('task_id', $taskId)->pluck('sub')->map(fn ($sub): string => (string) $sub)->all()]))),
        ];
    }
}

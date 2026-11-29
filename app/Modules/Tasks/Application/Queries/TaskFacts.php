<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * What other modules need to know about tasks without reading them themselves (notifications):
 * call inside the right workspace scope (RLS). Nothing here checks visibility — callers do.
 */
final class TaskFacts
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return array{title: string, assignee_sub: string|null, project_ids: list<string>, completed: bool, due_on: string|null, due_at: string|null, deleted: bool, created_by: string}|null */
    public function of(string $taskId): ?array
    {
        $task = $this->db->table('tasks')->where('id', $taskId)->first(['id', 'root_id', 'title', 'assignee_sub', 'completed_at', 'due_on', 'due_at', 'deleted_at', 'created_by']);
        if ($task === null) {
            return null;
        }

        return [
            'title' => (string) $task->title,
            'assignee_sub' => is_string($task->assignee_sub) ? $task->assignee_sub : null,
            'project_ids' => $this->db->table('project_tasks')->where('task_id', $task->root_id ?? $taskId)->pluck('project_id')->map(fn ($p): string => (string) $p)->all(),
            'completed' => $task->completed_at !== null,
            'due_on' => $task->due_on === null ? null : substr((string) $task->due_on, 0, 10),
            'due_at' => $task->due_at === null ? null : (string) $task->due_at,
            'deleted' => $task->deleted_at !== null,
            'created_by' => (string) $task->created_by,
        ];
    }

    /**
     * Titles and state of tasks already known to be visible (personal scope).
     *
     * @param  list<string>  $taskIds
     * @return array<string, array{title: string, completed: bool}>
     */
    public function titles(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        return $this->db->table('tasks')->whereIn('id', $taskIds)->get(['id', 'title', 'completed_at'])
            ->mapWithKeys(fn (object $t): array => [(string) $t->id => ['title' => (string) $t->title, 'completed' => $t->completed_at !== null]])->all();
    }
}

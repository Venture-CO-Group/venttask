<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;

/**
 * What other modules need to know about tasks without reading them themselves (notifications):
 * call inside the right workspace scope (RLS). Nothing here checks visibility — callers do.
 */
final class TaskFacts
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return array{title: string, assignee_sub: string|null, assignees: list<string>, project_ids: list<string>, completed: bool, due_on: string|null, due_at: string|null, deleted: bool, created_by: string}|null */
    public function of(string $taskId): ?array
    {
        $task = $this->db->table('tasks')->where('id', $taskId)->first(['id', 'root_id', 'title', 'assignee_sub', 'completed_at', 'due_on', 'due_at', 'deleted_at', 'created_by']);
        if ($task === null) {
            return null;
        }

        return [
            'title' => (string) $task->title,
            'assignee_sub' => is_string($task->assignee_sub) ? $task->assignee_sub : null,
            // ADR-0027: every assignee in order (the first is the primary).
            'assignees' => $this->db->table('task_assignees')->where('task_id', $taskId)->orderBy('position')->pluck('sub')->map(fn ($s): string => (string) $s)->all(),
            'project_ids' => $this->db->table('project_tasks')->where('task_id', $task->root_id ?? $taskId)->pluck('project_id')->map(fn ($p): string => (string) $p)->all(),
            'completed' => $task->completed_at !== null,
            'due_on' => $task->due_on === null ? null : substr((string) $task->due_on, 0, 10),
            'due_at' => $task->due_at === null ? null : (string) $task->due_at,
            'deleted' => $task->deleted_at !== null,
            'created_by' => (string) $task->created_by,
        ];
    }

    /**
     * Titles and state of tasks already known to be visible (personal scope). M6.10 (Figma
     * 153:25744): what an inline approval decision needs — the type, the status, the version for
     * If-Match, the one asked, and the request note (the approval's description, first 200 characters).
     *
     * @param  list<string>  $taskIds
     * @return array<string, array{title: string, completed: bool, type: string, approval_status: string|null, version: int, assignee_sub: string|null, assignees: list<string>, note: string|null, decided_by: string|null, decided_at: string|null, comment: string|null}>
     */
    public function titles(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        $lists = [];
        foreach ($this->db->table('task_assignees')->whereIn('task_id', $taskIds)->orderBy('task_id')->orderBy('position')->get(['task_id', 'sub']) as $a) {
            $lists[trim((string) $a->task_id)][] = (string) $a->sub;
        }

        return $this->db->table('tasks')->whereIn('id', $taskIds)->get(['id', 'title', 'completed_at', 'type', 'approval_status', 'version', 'assignee_sub', 'description_text', 'approval_decided_by', 'approval_decided_at', 'approval_comment'])
            ->mapWithKeys(fn (object $t): array => [(string) $t->id => [
                'assignees' => $lists[trim((string) $t->id)] ?? [],
                'title' => (string) $t->title,
                'completed' => $t->completed_at !== null,
                'type' => (string) ($t->type ?? 'task'),
                'approval_status' => is_string($t->approval_status) ? $t->approval_status : null,
                'version' => (int) $t->version,
                'assignee_sub' => is_string($t->assignee_sub) ? $t->assignee_sub : null,
                'note' => $t->type === 'approval' ? self::note($t->description_text) : null,
                'decided_by' => is_string($t->approval_decided_by) ? $t->approval_decided_by : null,
                'decided_at' => $t->approval_decided_at === null ? null : Carbon::parse((string) $t->approval_decided_at)->utc()->toIso8601ZuluString(),
                'comment' => is_string($t->approval_comment) ? $t->approval_comment : null,
            ]])->all();
    }

    private static function note(mixed $text): ?string
    {
        $line = is_string($text) ? trim((string) preg_replace('/\s+/u', ' ', $text)) : '';

        return $line === '' ? null : mb_substr($line, 0, 200);
    }
}

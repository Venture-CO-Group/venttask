<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Infrastructure;

use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseActivityLog implements ActivityLog
{
    /** The fields a timeline line may name; the description is named, never copied. */
    private const FIELDS = ['title', 'assignee_sub', 'priority', 'start_on', 'due_on', 'due_at', 'completed', 'project_id', 'section_id', 'parent_id', 'file', 'labels', 'field', 'value', 'recurrence', 'waiting_on', 'type', 'approval_status', 'comment', 'follow_up_of', 'follow_up', 'source', 'estimate_minutes', 'number'];

    public function __construct(private readonly ConnectionInterface $db) {}

    public function record(WorkspaceContext $context, string $taskId, string $kind, ?array $before, ?array $after): void
    {
        $data = ['before' => $this->pick($before), 'after' => $this->pick($after)];
        if (array_key_exists('description', $after ?? []) || array_key_exists('description', $before ?? [])) {
            $data['description'] = true;
        }
        $this->db->table('activities')->insert([
            'id' => (string) Str::ulid(),
            'workspace_id' => $context->workspaceId,
            'task_id' => $taskId,
            'actor_sub' => $context->sub,
            'kind' => $kind,
            'data' => json_encode($data, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private function pick(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }
        $picked = array_intersect_key($values, array_flip(self::FIELDS));
        if (array_key_exists('completed_at', $values) && ! array_key_exists('completed', $picked)) {
            $picked['completed'] = $values['completed_at'] !== null;
        }

        return $picked === [] ? null : $picked;
    }
}

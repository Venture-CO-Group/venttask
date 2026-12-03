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
    private const FIELDS = ['title', 'assignee_sub', 'assignees', 'priority', 'start_on', 'due_on', 'due_at', 'completed', 'project_id', 'section_id', 'parent_id', 'file', 'labels', 'field', 'value', 'recurrence', 'waiting_on', 'type', 'approval_status', 'comment', 'follow_up_of', 'follow_up', 'source', 'estimate_minutes', 'number'];

    /**
     * M6.9: the lines an assistant plan writes, per task, while asAssistant() runs (static: every
     * Action resolves its own instance of this class).
     *
     * @var array<string, array{context: WorkspaceContext, created: bool, before: array<string, mixed>, after: array<string, mixed>, description: bool}>|null
     */
    private static ?array $folding = null;

    /**
     * M7.8: the automation rule whose run writes the lines now, static like $folding.
     *
     * @var array{id: string, name: string}|null
     */
    private static ?array $automation = null;

    public function __construct(private readonly ConnectionInterface $db) {}

    public function asAutomation(string $ruleId, string $name, callable $work): mixed
    {
        $outer = self::$automation;
        self::$automation = ['id' => $ruleId, 'name' => $name];
        try {
            return $work();
        } finally {
            self::$automation = $outer;
        }
    }

    public function asAssistant(callable $work): mixed
    {
        $outer = self::$folding;
        self::$folding = [];
        try {
            $result = $work();
            /** @var array<string, array{context: WorkspaceContext, created: bool, before: array<string, mixed>, after: array<string, mixed>, description: bool}> $lines */
            $lines = self::$folding ?? [];
        } finally {
            self::$folding = $outer;
        }
        foreach ($lines as $taskId => $line) {
            $data = ['before' => $line['before'] === [] ? null : $line['before'], 'after' => $line['after'] === [] ? null : $line['after'], 'via' => 'ai', 'created' => $line['created']];
            if ($line['description']) {
                $data['description'] = true;
            }
            $this->insert($line['context'], (string) $taskId, 'assistant', $data);
        }

        return $result;
    }

    public function record(WorkspaceContext $context, string $taskId, string $kind, ?array $before, ?array $after): void
    {
        if (self::$folding !== null) {
            $line = self::$folding[$taskId] ?? ['context' => $context, 'created' => false, 'before' => [], 'after' => [], 'description' => false];
            $line['created'] = $line['created'] || $kind === 'created';
            // The first "before" of a field is what it was; the last "after" is what it is now.
            $line['before'] += $this->pick($before) ?? [];
            $line['after'] = [...$line['after'], ...($this->pick($after) ?? [])];
            $line['description'] = $line['description'] || array_key_exists('description', $after ?? []);
            self::$folding[$taskId] = $line;

            return;
        }
        $data = ['before' => $this->pick($before), 'after' => $this->pick($after)];
        if (array_key_exists('description', $after ?? []) || array_key_exists('description', $before ?? [])) {
            $data['description'] = true;
        }
        $this->insert($context, $taskId, $kind, $data);
    }

    /** @param  array<string, mixed>  $data */
    private function insert(WorkspaceContext $context, string $taskId, string $kind, array $data): void
    {
        if (self::$automation !== null) {
            $data['automation'] = self::$automation; // "Automation “name”" on the timeline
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

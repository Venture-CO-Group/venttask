<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Application\Support\EventCauses;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\EventCause;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Str;

/**
 * The bulk bar (UI/UX 5.3, M1.2): one change applied to every selected task — all or nothing,
 * each through the same Action (and checks) as a single change — and one Undo that brings every
 * task back to where it was.
 */
final class BulkTasks
{
    public const ACTIONS = ['assign', 'due', 'priority', 'complete', 'move', 'delete'];

    public function __construct(
        private readonly TaskWrites $writes,
        private readonly UpdateTask $update,
        private readonly PlaceTask $place,
        private readonly DeleteTask $delete,
        private readonly UndoTokens $undo,
    ) {}

    /**
     * @param  list<string>  $taskIds
     * @param  array<string, mixed>  $value  validated: assignee_sub | due_on / due_at | priority | completed | project_id + section_id
     * @return array{count: int, undo: IssuedUndo}
     */
    public function handle(WorkspaceContext $context, string $action, array $taskIds, array $value): array
    {
        // ADR-0022 / M7-terv: a bulk action is one event for an automation rule's rate — its per-task
        // events carry one batch id.
        return EventCauses::within(new EventCause([], (string) Str::ulid()), fn (): array => $this->writes->db->transaction(function () use ($context, $action, $taskIds, $value): array {
            $items = [];
            foreach (array_values(array_unique($taskIds)) as $taskId) {
                [$task] = $this->writes->find($context, $taskId);
                // Exactly what this action changes, as it was — the Undo puts back nothing else.
                $item = ['task_id' => $task->id, 'fields' => $this->snapshot($task, $action)];

                switch ($action) {
                    case 'delete':
                        $item['batch'] = $this->delete->trash($context, $task->id);
                        break;
                    case 'move':
                        $placement = ProjectTask::query()->where('task_id', $task->id)->where('project_id', (string) $value['project_id'])->first();
                        $item['placement'] = $placement === null ? null : ['project_id' => $placement->project_id, 'section_id' => $placement->section_id, 'position' => $placement->position];
                        $this->place->move($context, $task->id, ['project_id' => (string) $value['project_id'], 'section_id' => $value['section_id'] ?? null]);
                        $after = ProjectTask::query()->where('task_id', $task->id)->where('project_id', (string) $value['project_id'])->first();
                        $item['placement_after'] = $after?->position;
                        break;
                    default:
                        $this->update->handle($context, $task->id, $task->version, $this->changes($action, $value));
                }
                if ($action !== 'delete') {
                    // The Undo only applies while nobody else changed the task after this bulk.
                    $item['version_after'] = (int) $this->writes->db->table('tasks')->where('id', $task->id)->value('version');
                }
                $items[] = $item;
            }

            return ['count' => count($items), 'undo' => $this->undo->issue(UndoBulkTasks::class, ['action' => $action, 'items' => $items])];
        }));
    }

    /** @return array<string, mixed> */
    private function snapshot(Task $task, string $action): array
    {
        $completion = ['completed_at' => $task->completed_at?->utc()->toIso8601ZuluString(), 'completed_by' => $task->completed_by];

        return match ($action) {
            'assign' => ['assignees' => $task->assignees()], // ADR-0027: the Undo puts the whole list back
            'due' => ['due_on' => $task->due_on?->format('Y-m-d'), 'due_at' => $task->due_at?->utc()->toIso8601ZuluString()],
            'priority' => ['priority' => $task->priority],
            'complete', 'move' => $completion,
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function changes(string $action, array $value): array
    {
        return match ($action) {
            'assign' => ['assignee_sub' => $value['assignee_sub'] ?? null],
            'due' => array_key_exists('due_at', $value) && $value['due_at'] !== null
                ? ['due_at' => $value['due_at'], 'due_on' => null]
                : ['due_on' => $value['due_on'] ?? null, 'due_at' => null],
            'priority' => ['priority' => $value['priority']],
            'complete' => ['completed' => (bool) ($value['completed'] ?? true)],
            default => throw new \InvalidArgumentException("Unknown bulk action: {$action}"),
        };
    }
}

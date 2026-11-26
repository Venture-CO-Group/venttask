<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Application\Support\Positions;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Tasks\Application\Queries\UserClock;
use App\Modules\Tasks\Domain\Events\MyDayChanged;
use App\Modules\Tenancy\Application\Queries\AsPerson;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Str;

/**
 * "I do it today" (spec 6): puts a task the person can see into their My Day for a day — the due
 * date stays as it is — and orders it there (one write, ADR-0004). Personal: any role may plan.
 */
final class PlanMyDay
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly UserClock $clock,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
        private readonly Outbox $outbox,
        private readonly AsPerson $person,
    ) {}

    /** @param  array{date?: string|null, after_id?: string|null, before_id?: string|null}  $at */
    public function plan(WorkspaceContext $context, string $taskId, array $at = []): string
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $at): string {
            [$task] = $this->writes->find($context, $taskId);
            $date = $at['date'] ?? $this->clock->today($context->sub)->format('Y-m-d');
            $this->writes->lockList('my-day:'.$context->sub);

            // My Day spans every workspace of the person: the neighbours are read across all of them.
            $position = $this->person->run($context->sub, function () use ($context, $date, $task, $at): string {
                $siblings = $this->writes->db->table('my_day_entries as e')
                    ->join('tasks as t', 't.id', '=', 'e.task_id')
                    ->where('e.sub', $context->sub)->where('e.my_day_date', $date)->where('e.task_id', '<>', $task->id)
                    ->whereNull('t.deleted_at');

                return Positions::place($siblings, $at['after_id'] ?? null, $at['before_id'] ?? null, 'e.task_id', 'e.position');
            });

            $this->writes->db->statement(
                'insert into my_day_entries (id, workspace_id, task_id, sub, my_day_date, position, created_at, updated_at)
                 values (?, ?, ?, ?, ?, ?, now(), now())
                 on conflict (task_id, sub) do update set my_day_date = excluded.my_day_date, position = excluded.position, updated_at = now()',
                [(string) Str::ulid(), $context->workspaceId, $task->id, $context->sub, $date, $position],
            );
            $this->audit->record('task.my_day_planned', $context->workspaceId, 'task', $task->id, null, ['date' => $date], $context->sub);
            $this->outbox->record(new MyDayChanged('planned', $context->sub, (string) $context->workspaceId));

            return $date;
        });
    }

    /** @return IssuedUndo|null an Undo that puts it back on its day and in its place; null if it was not planned */
    public function remove(WorkspaceContext $context, string $taskId): ?IssuedUndo
    {
        return $this->writes->db->transaction(function () use ($context, $taskId): ?IssuedUndo {
            [$task] = $this->writes->find($context, $taskId);
            $entry = $this->writes->db->table('my_day_entries')->where('task_id', $task->id)->where('sub', $context->sub)->lockForUpdate()->first();
            if ($entry === null) {
                return null;
            }
            $this->writes->db->table('my_day_entries')->where('id', $entry->id)->delete();
            $snapshot = ['task_id' => $task->id, 'date' => substr((string) $entry->my_day_date, 0, 10), 'position' => (string) $entry->position];
            $this->audit->record('task.my_day_removed', $context->workspaceId, 'task', $task->id, $snapshot, null, $context->sub);
            $this->outbox->record(new MyDayChanged('removed', $context->sub, (string) $context->workspaceId));

            return $this->undo->issue(RestoreMyDayEntry::class, $snapshot);
        });
    }

    /** @param  array{task_id: string, date: string, position: string}  $snapshot */
    public function restore(WorkspaceContext $context, array $snapshot): void
    {
        $this->writes->db->transaction(function () use ($context, $snapshot): void {
            [$task] = $this->writes->find($context, $snapshot['task_id']);
            $this->writes->lockList('my-day:'.$context->sub);
            // Planned again meanwhile: that newer plan stays.
            $inserted = $this->writes->db->affectingStatement(
                'insert into my_day_entries (id, workspace_id, task_id, sub, my_day_date, position, created_at, updated_at)
                 values (?, ?, ?, ?, ?, ?, now(), now()) on conflict (task_id, sub) do nothing',
                [(string) Str::ulid(), $context->workspaceId, $task->id, $context->sub, $snapshot['date'], $snapshot['position']],
            );
            if ($inserted > 0) {
                $this->audit->record('task.my_day_planned', $context->workspaceId, 'task', $task->id, null, ['date' => $snapshot['date']], $context->sub);
                $this->outbox->record(new MyDayChanged('planned', $context->sub, (string) $context->workspaceId));
            }
        });
    }
}

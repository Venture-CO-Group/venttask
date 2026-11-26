<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Application\Support\Positions;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Tasks\Application\Queries\UserClock;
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
    ) {}

    /** @param  array{date?: string|null, after_id?: string|null, before_id?: string|null}  $at */
    public function plan(WorkspaceContext $context, string $taskId, array $at = []): string
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $at): string {
            [$task] = $this->writes->find($context, $taskId);
            $date = $at['date'] ?? $this->clock->today($context->sub)->format('Y-m-d');
            $this->writes->lockList('my-day:'.$context->sub);

            $siblings = $this->writes->db->table('my_day_entries as e')
                ->join('tasks as t', 't.id', '=', 'e.task_id')
                ->where('e.sub', $context->sub)->where('e.my_day_date', $date)->where('e.task_id', '<>', $task->id)
                ->whereNull('t.deleted_at')
                ->select('e.task_id', 'e.position');
            $position = Positions::place($siblings, $at['after_id'] ?? null, $at['before_id'] ?? null, 'e.task_id', 'e.position');

            $this->writes->db->statement(
                'insert into my_day_entries (id, workspace_id, task_id, sub, my_day_date, position, created_at, updated_at)
                 values (?, ?, ?, ?, ?, ?, now(), now())
                 on conflict (task_id, sub) do update set my_day_date = excluded.my_day_date, position = excluded.position, updated_at = now()',
                [(string) Str::ulid(), $context->workspaceId, $task->id, $context->sub, $date, $position],
            );
            $this->audit->record('task.my_day_planned', $context->workspaceId, 'task', $task->id, null, ['date' => $date], $context->sub);

            return $date;
        });
    }

    public function remove(WorkspaceContext $context, string $taskId): void
    {
        $this->writes->db->transaction(function () use ($context, $taskId): void {
            [$task] = $this->writes->find($context, $taskId);
            $removed = $this->writes->db->table('my_day_entries')->where('task_id', $task->id)->where('sub', $context->sub)->delete();
            if ($removed > 0) {
                $this->audit->record('task.my_day_removed', $context->workspaceId, 'task', $task->id, null, null, $context->sub);
            }
        });
    }
}

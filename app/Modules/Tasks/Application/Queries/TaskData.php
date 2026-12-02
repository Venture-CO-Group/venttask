<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Tasks the person created or is assigned, and their My Day plan, for the personal data export.
 * Rule 2 (M5 security review B2): a task they may no longer see (a private project they left) is
 * listed by id only — never its current title, which others may have changed since.
 */
final class TaskData implements PersonalDataSource
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly MyWorkspaces $workspaces,
        private readonly TaskAccess $access,
    ) {}

    public function section(): string
    {
        return 'tasks';
    }

    public function for(string $sub): array
    {
        $memberships = $this->workspaces->handle($sub);
        if ($memberships === []) {
            return ['items' => [], 'my_day' => [], 'reminders' => [], 'time_entries' => []];
        }
        $names = array_column($memberships, 'name', 'id');
        $clauses = [];
        $bindings = [];
        foreach ($memberships as $m) {
            [$sql, $b] = $this->access->visibleSql(WorkspaceContext::scoped($sub, $m['id'], $m['role']), 'tasks');
            $clauses[] = "(tasks.workspace_id = ? and {$sql})";
            $bindings = [...$bindings, $m['id'], ...$b];
        }
        $visible = '('.implode(' or ', $clauses).')';

        $rows = $this->db->select(
            "select tasks.id, tasks.workspace_id, tasks.title, tasks.due_on, tasks.completed_at, tasks.created_at,
                    (tasks.created_by = ?) as created, exists (select 1 from task_assignees ta where ta.task_id = tasks.id and ta.sub = ?) as assigned, {$visible} as visible
               from tasks
              where tasks.deleted_at is null and (tasks.created_by = ? or exists (select 1 from task_assignees tb where tb.task_id = tasks.id and tb.sub = ?))
              order by tasks.created_at",
            [$sub, $sub, ...$bindings, $sub, $sub],
        );

        return [
            'items' => array_map(fn (object $r): array => [
                'id' => trim((string) $r->id),
                'workspace' => $names[trim((string) $r->workspace_id)] ?? null,
                'title' => $r->visible ? (string) $r->title : null,
                'visible_to_you' => (bool) $r->visible,
                'due_on' => $r->visible ? $r->due_on : null,
                'completed_at' => $r->visible ? $r->completed_at : null,
                'created_at' => (string) $r->created_at,
                'created_by_me' => (bool) $r->created, 'assigned_to_me' => (bool) $r->assigned,
            ], $rows),
            'my_day' => array_map(fn (object $r): array => ['task_id' => trim((string) $r->task_id), 'date' => (string) $r->my_day_date],
                $this->db->select('select task_id, my_day_date from my_day_entries where sub = ? order by my_day_date', [$sub])),
            // M6.2 T8: the person's own reminders (the task by id: its title is in "items" when visible).
            'reminders' => array_map(fn (object $r): array => TaskReminderView::of($r),
                $this->db->select('select id, task_id, remind_at, state, auto from task_reminders where sub = ? order by remind_at', [$sub])),
            // M6.4 T5: the person's own time entries (the task by id, as above).
            'time_entries' => array_map(fn (object $r): array => [
                'id' => trim((string) $r->id), 'task_id' => trim((string) $r->task_id), 'source' => (string) $r->source, 'spent_on' => substr((string) $r->spent_on, 0, 10),
                'started_at' => $r->started_at, 'ended_at' => $r->ended_at, 'minutes' => $r->minutes === null ? null : (int) $r->minutes, 'note' => $r->note,
            ], $this->db->select('select id, task_id, source, spent_on, started_at, ended_at, minutes, note from time_entries where sub = ? order by spent_on, id', [$sub])),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Tasks\Domain\Contracts\ReminderLedger;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseReminderLedger implements ReminderLedger
{
    public function due(ConnectionInterface $db, DateTimeImmutable $now, int $limit = 5000): array
    {
        $rows = $db->select(
            "select r.id, r.workspace_id, r.task_id, r.sub, r.remind_at, t.title,
                    coalesce((select json_agg(pt.project_id) from project_tasks pt where pt.task_id = t.root_id), '[]') as project_ids
               from task_reminders r join tasks t on t.id = r.task_id
              where r.state = 'pending' and r.notified_at is null and r.remind_at <= ? and t.deleted_at is null
              order by r.remind_at, r.id limit {$limit}",
            [$now->format(DATE_ATOM)],
        );

        return array_map(fn (object $r): array => [
            'id' => trim((string) $r->id), 'workspace_id' => trim((string) $r->workspace_id), 'task_id' => trim((string) $r->task_id), 'sub' => (string) $r->sub,
            'remind_at' => (new DateTimeImmutable((string) $r->remind_at))->format(DATE_ATOM), 'title' => (string) $r->title,
            'project_ids' => array_map(fn ($id): string => trim((string) $id), json_decode((string) $r->project_ids, true) ?: []),
        ], $rows);
    }

    public function assignedDueAround(ConnectionInterface $db, DateTimeImmutable $now, array $subs): array
    {
        if ($subs === []) {
            return [];
        }
        // A day either side covers every time zone; the caller works out each person's 09:00.
        $from = $now->modify('-2 day')->format('Y-m-d');
        $to = $now->modify('+2 day')->format('Y-m-d');
        $marks = implode(',', array_fill(0, count($subs), '?'));
        $rows = $db->select(
            "select t.id, t.workspace_id, a.sub as assignee_sub, t.due_on, t.due_at from tasks t join task_assignees a on a.task_id = t.id
              where t.deleted_at is null and t.completed_at is null and a.sub in ({$marks})
                and (t.due_on between ?::date and ?::date or (t.due_at at time zone 'UTC')::date between ?::date and ?::date)
              order by t.id, a.position limit 60000",
            [...$subs, $from, $to, $from, $to],
        );

        return array_map(fn (object $r): array => [
            'id' => trim((string) $r->id), 'workspace_id' => trim((string) $r->workspace_id), 'assignee_sub' => (string) $r->assignee_sub,
            'due_on' => $r->due_on === null ? null : substr((string) $r->due_on, 0, 10), 'due_at' => $r->due_at === null ? null : (string) $r->due_at,
        ], $rows);
    }

    public function addAuto(ConnectionInterface $db, string $workspaceId, string $taskId, string $sub, DateTimeImmutable $at): bool
    {
        return $db->affectingStatement(
            "insert into task_reminders (id, workspace_id, task_id, sub, remind_at, state, auto, created_at, updated_at)
             values (?, ?, ?, ?, ?, 'pending', true, now(), now()) on conflict (task_id, sub, remind_at) where auto do nothing",
            [(string) Str::ulid(), $workspaceId, $taskId, $sub, $at->format(DATE_ATOM)],
        ) > 0;
    }

    public function markNotified(ConnectionInterface $db, array $ids, DateTimeImmutable $now): void
    {
        foreach (array_chunk($ids, 1000) as $chunk) {
            $db->table('task_reminders')->whereIn('id', $chunk)->update(['notified_at' => $now->format(DATE_ATOM), 'updated_at' => $now->format(DATE_ATOM)]);
        }
    }
}

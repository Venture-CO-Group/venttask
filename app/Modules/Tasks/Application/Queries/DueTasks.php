<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;

/** Open, assigned tasks due around a moment — for the daily "due" notifications (spec 10). */
final class DueTasks
{
    /**
     * @param  ConnectionInterface  $db  the owner connection (every workspace) or a scoped one
     * @return list<array{id: string, workspace_id: string, title: string, assignee_sub: string, due_on: string|null, due_at: string|null, project_ids: list<string>}>
     */
    public function around(ConnectionInterface $db, DateTimeImmutable $now, int $days = 2): array
    {
        $from = $now->modify("-{$days} day")->format('Y-m-d');
        $to = $now->modify("+{$days} day")->format('Y-m-d');
        $rows = $db->select(
            // ADR-0027: one row per assignee — every assignee is told, in their own time zone.
            "select t.id, t.workspace_id, t.title, a.sub as assignee_sub, t.due_on, t.due_at,
                    coalesce((select json_agg(pt.project_id) from project_tasks pt where pt.task_id = t.root_id), '[]') as project_ids
             from tasks t join task_assignees a on a.task_id = t.id
             where t.deleted_at is null and t.completed_at is null
               and (t.due_on between ?::date and ?::date or (t.due_at at time zone 'UTC')::date between ?::date and ?::date)
             order by t.id, a.position limit 60000",
            [$from, $to, $from, $to],
        );

        return array_map(fn (object $r): array => [
            'id' => trim((string) $r->id), 'workspace_id' => trim((string) $r->workspace_id), 'title' => (string) $r->title, 'assignee_sub' => (string) $r->assignee_sub,
            'due_on' => $r->due_on === null ? null : substr((string) $r->due_on, 0, 10), 'due_at' => $r->due_at === null ? null : (string) $r->due_at,
            'project_ids' => array_map(fn ($id): string => trim((string) $id), json_decode((string) $r->project_ids, true) ?: []),
        ], $rows);
    }
}

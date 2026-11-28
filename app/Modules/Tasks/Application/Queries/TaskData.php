<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use Illuminate\Database\ConnectionInterface;

/** Tasks the person created or is assigned, and their My Day plan, for the personal data export. */
final class TaskData implements PersonalDataSource
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function section(): string
    {
        return 'tasks';
    }

    public function for(string $sub): array
    {
        $rows = $this->db->select(
            'select t.id, t.title, t.due_on, t.completed_at, t.created_at, w.name as workspace,
                    (t.created_by = ?) as created, (t.assignee_sub = ?) as assigned
               from tasks t join workspaces w on w.id = t.workspace_id
              where t.deleted_at is null and (t.created_by = ? or t.assignee_sub = ?)
              order by t.created_at',
            [$sub, $sub, $sub, $sub],
        );

        return [
            'items' => array_map(fn (object $r): array => [
                'id' => trim((string) $r->id), 'workspace' => (string) $r->workspace, 'title' => (string) $r->title,
                'due_on' => $r->due_on, 'completed_at' => $r->completed_at, 'created_at' => (string) $r->created_at,
                'created_by_me' => (bool) $r->created, 'assigned_to_me' => (bool) $r->assigned,
            ], $rows),
            'my_day' => array_map(fn (object $r): array => ['task_id' => trim((string) $r->task_id), 'date' => (string) $r->my_day_date],
                $this->db->select('select task_id, my_day_date from my_day_entries where sub = ? order by my_day_date', [$sub])),
        ];
    }
}

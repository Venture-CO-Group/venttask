<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Tasks\Domain\Contracts\LoggedTime;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.4 T5: the time entries behind the Dashboard's "estimated vs logged" and "time logged" cards.
 * A top-level task's minutes are its own and all its subtasks' (dev note 1), finished entries only
 * (a running timer counts once it stops); trashed subtasks do not count.
 */
final class DatabaseLoggedTime implements LoggedTime
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function enabled(): bool
    {
        return true;
    }

    public function minutesFor(WorkspaceContext $context, array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($taskIds, 1000) as $chunk) {
            foreach ($this->db->select(
                'select t.root_id, sum(e.minutes) as minutes
                 from time_entries e join tasks t on t.id = e.task_id
                 where t.root_id = any(?::char(26)[]) and t.workspace_id = ? and t.deleted_at is null and e.minutes is not null
                 group by t.root_id',
                ['{'.implode(',', $chunk).'}', $context->workspaceId],
            ) as $r) {
                $out[trim((string) $r->root_id)] = (int) $r->minutes;
            }
        }

        return $out;
    }

    public function minutesByAuthor(WorkspaceContext $context, array $taskIds): array
    {
        $out = [];
        foreach (array_chunk($taskIds, 1000) as $chunk) {
            foreach ($this->db->select(
                'select e.sub, sum(e.minutes) as minutes
                 from time_entries e join tasks t on t.id = e.task_id
                 where t.root_id = any(?::char(26)[]) and t.workspace_id = ? and t.deleted_at is null and e.minutes is not null
                 group by e.sub',
                ['{'.implode(',', $chunk).'}', $context->workspaceId],
            ) as $r) {
                $out[(string) $r->sub] = ($out[(string) $r->sub] ?? 0) + (int) $r->minutes;
            }
        }

        return $out;
    }
}

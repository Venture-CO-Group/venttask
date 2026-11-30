<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * spec 23.2 T8: the reminders the scheduler tells (Notifications). Every method takes the
 * connection the scheduler reads with (the owner connection: every workspace at once).
 */
interface ReminderLedger
{
    /**
     * Pending reminders whose moment came, not yet told, on live tasks.
     *
     * @return list<array{id: string, workspace_id: string, task_id: string, sub: string, remind_at: string, title: string, project_ids: list<string>}>
     */
    public function due(ConnectionInterface $db, DateTimeImmutable $now, int $limit = 5000): array;

    /**
     * Open tasks assigned to these people with a due date around now (for the automatic reminders).
     *
     * @param  list<string>  $subs
     * @return list<array{id: string, workspace_id: string, assignee_sub: string, due_on: string|null, due_at: string|null}>
     */
    public function assignedDueAround(ConnectionInterface $db, DateTimeImmutable $now, array $subs): array;

    /** An automatic reminder (once per task, person and moment); false if it already existed. */
    public function addAuto(ConnectionInterface $db, string $workspaceId, string $taskId, string $sub, DateTimeImmutable $at): bool;

    /** @param  list<string>  $ids */
    public function markNotified(ConnectionInterface $db, array $ids, DateTimeImmutable $now): void;
}

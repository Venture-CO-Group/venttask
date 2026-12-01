<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Tasks\Application\Queries\DueTasks;
use App\Modules\Tasks\Application\Queries\UserClock;
use App\Modules\Tenancy\Application\Queries\DeletedWorkspaces;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;

/**
 * spec 10: "my task is due tomorrow / today / overdue" — for the assignee, in the assignee's own
 * day: "today" is today where they are, and the line arrives in their morning, not at UTC midnight.
 * Once a day each (the event id carries their local date); overdue only the day after it was due.
 */
final class NotifyDueTasks
{
    public const ACTOR = 'system:due';

    /** The hour of the person's day from which the lines may arrive. */
    public const MORNING = 8;

    public function __construct(
        private readonly WorkspaceScope $scope,
        private readonly Notify $notify,
        private readonly DueTasks $due,
        private readonly DeletedWorkspaces $deleted,
        private readonly UserClock $clock,
    ) {}

    /**
     * @param  ConnectionInterface  $db  owner (every workspace) or a scoped connection
     * @param  int  $fromHour  0 sends at any hour (a manual run); the hourly schedule uses MORNING
     */
    public function run(ConnectionInterface $db, DateTimeImmutable $now, int $fromHour = self::MORNING): int
    {
        $zones = [];
        $byWorkspace = [];
        $deleted = array_flip($this->deleted->ids($db)); // M6.12: a deleted workspace tells nobody anything
        foreach ($this->due->around($db, $now) as $task) {
            if (isset($deleted[$task['workspace_id']])) {
                continue;
            }
            $zone = $zones[$task['assignee_sub']] ??= $this->clock->timeZone($task['assignee_sub']);
            $local = $now->setTimezone($zone);
            if ((int) $local->format('G') < $fromHour) {
                continue; // not their morning yet; a later run today tells them
            }
            $today = $local->format('Y-m-d');
            // A timed due date falls on the day it has where the assignee is.
            $dueDay = $task['due_on'] ?? (new DateTimeImmutable((string) $task['due_at'], new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
            $kind = match ((int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable($dueDay))->format('%r%a')) {
                0 => 'due_today', 1 => 'due_tomorrow', -1 => 'overdue', default => null,
            };
            if ($kind !== null) {
                $byWorkspace[$task['workspace_id']][] = [$task, $kind, $today, $dueDay];
            }
        }
        $sent = 0;
        foreach ($byWorkspace as $workspaceId => $items) {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, (string) $workspaceId, 'owner'), function () use ($items, &$sent): void {
                foreach ($items as [$task, $kind, $today, $dueDay]) {
                    $sent += count($this->notify->people("due:{$task['id']}:{$today}", $task['workspace_id'], $kind, $task['id'], self::ACTOR,
                        [$task['assignee_sub']], $task['project_ids'], ['title' => $task['title'], 'due_on' => $task['due_on'] === null ? null : $dueDay, 'due_at' => $task['due_at']]));
                }
            });
        }

        return $sent;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Notifications\Domain\Events\ReminderFired;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Tasks\Application\Queries\UserClock;
use App\Modules\Tasks\Domain\Contracts\ReminderLedger;
use App\Modules\Tenancy\Application\Queries\DeletedWorkspaces;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;

/**
 * spec 23.2 T8 (Figma 138:19620): every minute, the reminders whose moment came reach their owner
 * — in the Inbox always (quiet hours never drop it), by e-mail if they chose it (Notify +
 * SendNotificationEmails, which keep quiet hours), and as a browser push from M6.7 (ReminderFired).
 * Before that, the automatic ones are added: "1 day before due" and "On the due date", each at
 * 09:00 where the assignee is, for those who switched them on.
 */
final class SendTaskReminders
{
    public const ACTOR = 'system:reminder';

    /** The automatic reminders' hour of the person's day. */
    public const AUTO_HOUR = 9;

    public function __construct(
        private readonly WorkspaceScope $scope,
        private readonly Notify $notify,
        private readonly ReminderLedger $ledger,
        private readonly UserClock $clock,
        private readonly Outbox $outbox,
        private readonly DeletedWorkspaces $deleted,
    ) {}

    /** @param  ConnectionInterface  $db  the owner connection (every workspace) */
    public function run(ConnectionInterface $db, DateTimeImmutable $now): int
    {
        $this->addAutomatic($db, $now);

        $byWorkspace = [];
        foreach ($this->ledger->due($db, $now) as $reminder) {
            $byWorkspace[$reminder['workspace_id']][] = $reminder;
        }
        // M6.12: a deleted workspace's reminders are not told — and marked, like a task no longer visible.
        $deleted = array_flip($this->deleted->ids($db));
        $sent = 0;
        foreach ($byWorkspace as $workspaceId => $reminders) {
            if (isset($deleted[(string) $workspaceId])) {
                continue;
            }
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, (string) $workspaceId, 'owner'), function () use ($reminders, &$sent): void {
                foreach ($reminders as $r) {
                    // The event id carries the moment: a snoozed reminder is told again, a rerun never twice.
                    $told = $this->notify->people("reminder:{$r['id']}:{$r['remind_at']}", $r['workspace_id'], 'reminder', $r['task_id'], self::ACTOR,
                        [$r['sub']], $r['project_ids'], ['title' => $r['title'], 'remind_at' => $r['remind_at'], 'reminder_id' => $r['id']]);
                    if ($told !== []) {
                        $this->outbox->record(new ReminderFired($r['workspace_id'], $r['sub'], $r['task_id'], $r['id']));
                        $sent++;
                    }
                }
            });
        }
        // Told, or not to be told (no longer visible, left the workspace): never tried again.
        $this->ledger->markNotified($db, array_merge(...array_map(fn (array $rs): array => array_column($rs, 'id'), array_values($byWorkspace)) ?: [[]]), $now);

        return $sent;
    }

    private function addAutomatic(ConnectionInterface $db, DateTimeImmutable $now): void
    {
        $settings = [];
        foreach ($db->select("select sub, settings->'reminders' as reminders from notification_preferences
                              where (settings->'reminders'->>'day_before')::boolean is true or (settings->'reminders'->>'on_due')::boolean is true") as $row) {
            $settings[(string) $row->sub] = json_decode((string) $row->reminders, true) ?: [];
        }
        $zones = [];
        $deleted = array_flip($this->deleted->ids($db));
        foreach ($this->ledger->assignedDueAround($db, $now, array_keys($settings)) as $task) {
            if (isset($deleted[$task['workspace_id']])) {
                continue; // M6.12
            }
            $sub = $task['assignee_sub'];
            $zone = $zones[$sub] ??= $this->clock->timeZone($sub);
            $dueDay = $task['due_on'] ?? (new DateTimeImmutable((string) $task['due_at'], new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
            $moments = [];
            if ($settings[$sub]['day_before'] ?? false) {
                $moments[] = (new DateTimeImmutable($dueDay.' 00:00:00', $zone))->modify('-1 day')->setTime(self::AUTO_HOUR, 0);
            }
            if ($settings[$sub]['on_due'] ?? false) {
                $moments[] = (new DateTimeImmutable($dueDay.' 00:00:00', $zone))->setTime(self::AUTO_HOUR, 0);
            }
            foreach ($moments as $at) {
                // Only a moment that just came (within the day): a task given a date in the past gets none.
                if ($at <= $now && $at > $now->modify('-1 day')) {
                    $this->ledger->addAuto($db, $task['workspace_id'], $task['id'], $sub, $at->setTimezone(new DateTimeZone('UTC')));
                }
            }
        }
    }
}

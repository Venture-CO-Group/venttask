<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Application\Queries\FocusSession;
use App\Modules\Accounts\Application\Queries\OutOfOffice;
use App\Modules\Notifications\Application\Queries\NotificationSettings;
use App\Modules\Notifications\Domain\Contracts\PushSender;
use App\Modules\Notifications\Domain\DeliveryWindow;
use App\Modules\Notifications\Domain\Events\ReminderFired;
use App\Modules\Notifications\Domain\ProjectLine;
use App\Modules\Notifications\Domain\PushDevice;
use App\Modules\Notifications\Domain\PushOutcome;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * M6.7 E5 (spec 23.7, Figma 136:16693 · 146:25502): the browser pushes that are due. Per person:
 * nothing while out of office (the Inbox has it), nothing about what they can no longer see, and
 * nothing in their quiet hours, off their work days or while a focus phase runs — those wait until
 * then, like the e-mail. A person's due lines go out as ONE wake-up per browser; the service worker
 * fetches the lines (PushLines). A browser the push service says is gone is forgotten.
 */
final class SendPushes
{
    public function __construct(
        private readonly PushSender $sender,
        private readonly ManagePushDevices $devices,
        private readonly NotificationSettings $settings,
        private readonly AccountSettings $accounts,
        private readonly OutOfOffice $away,
        private readonly FocusSession $focus,
        private readonly AsMember $member,
        private readonly TaskAccess $tasks,
        private readonly ProjectAccess $projects,
    ) {}

    /**
     * @param  ConnectionInterface  $db  the owner connection (every workspace), or a scoped one
     * @return int how many people were woken
     */
    public function run(ConnectionInterface $db, DateTimeImmutable $now, ?string $onlySub = null): int
    {
        $rows = $db->table('notification_deliveries as d')->join('notifications as n', 'n.id', '=', 'd.notification_id')
            ->where('d.status', 'pending')->where('d.channel', 'push')->where('d.available_at', '<=', $now->format(DATE_ATOM))
            ->when($onlySub !== null, fn ($q) => $q->where('d.sub', $onlySub))
            ->orderBy('d.created_at')->limit(500)
            ->get(['d.id', 'd.sub', 'd.workspace_id', 'n.kind', 'n.task_id', 'n.data']);
        $woken = 0;
        foreach ($rows->groupBy('sub') as $sub => $group) {
            $sub = (string) $sub;
            $settings = $this->settings->of($sub);
            $skip = [];
            $due = [];
            $awayNow = $this->away->routing($sub, $now) !== null; // out of office: no push at all (M6.1)
            foreach ($group as $row) {
                $wants = $settings['events'][NotificationSettings::KIND_GROUP[$row->kind] ?? 'followed']['push'] ?? false;
                $ok = ! $awayNow && $wants && $this->stillSees($sub, (string) $row->workspace_id, $row->task_id === null ? null : (string) $row->task_id, self::projectOf($row));
                $ok ? $due[] = (string) $row->id : $skip[] = (string) $row->id;
            }
            if ($skip !== []) {
                $db->table('notification_deliveries')->whereIn('id', $skip)->update(['status' => 'skipped']);
            }
            if ($due === []) {
                continue;
            }
            $holdUntil = DeliveryWindow::holdUntil($settings['quiet'], $settings['workdays'], $this->zone($sub), $now, $this->focus->holdUntil($sub, $now));
            if ($holdUntil !== null) {
                $db->table('notification_deliveries')->whereIn('id', $due)->update(['available_at' => $holdUntil->format(DATE_ATOM)]);

                continue;
            }
            $browsers = $this->devices->devices($sub);
            // Sent = ready for the browser to fetch (with the moment, the device's cursor compares to it).
            $db->table('notification_deliveries')->whereIn('id', $due)->update(['status' => $browsers === [] ? 'skipped' : 'sent', 'sent_at' => $now->format(DATE_ATOM)]);
            if ($this->wake($browsers)) {
                $woken++;
            }
        }

        return $woken;
    }

    /** "Send test" (Figma 136:16693): this browser only, at once — the person asked for it. */
    public function test(string $sub, string $deviceId): bool
    {
        return $this->wake($this->devices->devices($sub, $deviceId));
    }

    /**
     * M6.2 T8 hook: a reminder reached its owner's Inbox — their browsers hear about it now rather
     * than at the next minute's run (quiet hours, work days and focus still hold it).
     */
    public function handle(ReminderFired $event): void
    {
        $this->run(DB::connection('pgsql_owner'), now()->toDateTimeImmutable(), $event->sub);
    }

    /** @param  list<PushDevice>  $browsers */
    private function wake(array $browsers): bool
    {
        $any = false;
        foreach ($browsers as $device) {
            $outcome = $this->sender->send($device);
            if ($outcome === PushOutcome::Gone) {
                $this->devices->forgetDevice($device->id);
            }
            $any = $any || $outcome === PushOutcome::Sent;
        }

        return $any;
    }

    private function stillSees(string $sub, string $workspaceId, ?string $taskId, ?string $projectId): bool
    {
        return $this->member->run($sub, $workspaceId, fn (WorkspaceContext $ctx): bool => ($taskId === null || $this->tasks->roleForId($ctx, $taskId) !== null)
            && ($projectId === null || $this->projects->roleFor($ctx, $projectId) !== null)) === true;
    }

    private static function projectOf(object $row): ?string
    {
        if (! ProjectLine::is((string) $row->kind)) {
            return null;
        }
        $id = (json_decode((string) $row->data, true) ?: [])['project_id'] ?? null;

        return is_string($id) ? $id : null;
    }

    private function zone(string $sub): DateTimeZone
    {
        try {
            return new DateTimeZone((string) $this->accounts->preferences($sub)['timezone']);
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }
}

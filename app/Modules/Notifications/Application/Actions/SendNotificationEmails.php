<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Application\Queries\FocusSession;
use App\Modules\Accounts\Application\Queries\OutOfOffice;
use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Notifications\Application\Queries\NotificationSettings;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Notifications\Domain\MailRejected;
use App\Modules\Notifications\Domain\ProjectLine;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends the e-mails that are due (spec 10) through ventMail only (Mailer): in the recipient's
 * language, never in their quiet hours (it waits until they end), comments on one task together,
 * each once (the Idempotency-Key is the delivery). The text is ours (the message catalogue); the
 * layout is ventMail's stored template `venttask_notification`.
 */
final class SendNotificationEmails
{
    public function __construct(
        private readonly Mailer $mailer,
        private readonly NotificationSettings $settings,
        private readonly AccountSettings $accounts,
        private readonly ProfileNames $names,
        private readonly MyWorkspaces $workspaces,
        private readonly Messages $messages,
        private readonly AsMember $member,
        private readonly TaskAccess $tasks,
        private readonly OutOfOffice $away,
        private readonly ProjectAccess $projects,
        private readonly FocusSession $focus,
    ) {}

    /** @param  ConnectionInterface  $db  the owner connection (every workspace), or a scoped one */
    public function run(ConnectionInterface $db, DateTimeImmutable $now): int
    {
        $rows = $db->table('notification_deliveries as d')->join('notifications as n', 'n.id', '=', 'd.notification_id')
            ->where('d.status', 'pending')->where('d.channel', 'email')->where('d.available_at', '<=', $now->format(DATE_ATOM))
            ->orderBy('d.created_at')->limit(500)
            ->get(['d.id', 'd.sub', 'd.workspace_id', 'n.kind', 'n.task_id', 'n.actor_sub', 'n.data']);
        // Comments on one task to one person go out as one e-mail.
        $groups = $rows->groupBy(fn (object $r): string => $r->kind === 'commented' ? "c|{$r->sub}|{$r->task_id}" : "d|{$r->id}");
        $sent = 0;
        foreach ($groups as $group) {
            $first = $group->first();
            $ids = $group->pluck('id')->map(fn ($id): string => (string) $id)->all();
            $sub = (string) $first->sub;
            $settings = $this->settings->of($sub);
            $wants = $settings['events'][NotificationSettings::KIND_GROUP[$first->kind] ?? 'followed']['email'] ?? false;
            $email = $this->accounts->email($sub);
            // M6.1: away with "Inbox only" — the Inbox has it; no e-mail now or later.
            $inboxOnly = ($this->away->routing($sub, $now)['inbox_only'] ?? false) === true;
            if (! $wants || $inboxOnly || $email === null || ! $this->stillSees($sub, (string) $first->workspace_id, $first->task_id === null ? null : (string) $first->task_id, self::projectOf($first))) {
                $db->table('notification_deliveries')->whereIn('id', $ids)->update(['status' => 'skipped']);

                continue;
            }
            $quietUntil = $this->quietUntil($settings['quiet'], $this->zone($sub), $now);
            // M6.4 U7: while the person focuses (a running Pomodoro focus phase) the e-mail waits too.
            $focusUntil = $this->focus->holdUntil($sub, $now);
            if ($focusUntil !== null && ($quietUntil === null || $focusUntil > $quietUntil)) {
                $quietUntil = $focusUntil;
            }
            if ($quietUntil !== null) {
                $db->table('notification_deliveries')->whereIn('id', $ids)->update(['available_at' => $quietUntil->format(DATE_ATOM)]);

                continue;
            }
            try {
                $this->mailer->send('venttask_notification', $email, $this->accounts->locale($sub), $this->compose($first, $group->count()), 'mail:'.$ids[0]);
            } catch (MailRejected) {
                // Refused for good (suppressed address, unknown template…): trying every minute would not help.
                $db->table('notification_deliveries')->whereIn('id', $ids)->update(['status' => 'failed']);

                continue;
            } catch (Throwable $e) {
                // Stays pending: the next run tries again with the same Idempotency-Key; the others go on.
                Log::warning('mail.failed', ['event' => 'mail.failed', 'delivery_id' => $ids[0], 'workspace_id' => (string) $first->workspace_id, 'error' => $e::class]);

                continue;
            }
            $db->table('notification_deliveries')->whereIn('id', $ids)->update(['status' => 'sent', 'sent_at' => $now->format(DATE_ATOM)]);
            $sent++;
        }

        return $sent;
    }

    /** @return array<string, scalar|null> the template's variables, already in the recipient's language */
    private function compose(object $row, int $count): array
    {
        $sub = (string) $row->sub;
        $locale = $this->accounts->locale($sub);
        $data = json_decode((string) $row->data, true) ?: [];
        $workspace = collect($this->workspaces->handle($sub))->firstWhere('id', (string) $row->workspace_id);
        $actor = is_string($row->actor_sub) && ! str_starts_with($row->actor_sub, 'system:') ? ($this->names->of([$row->actor_sub])[$row->actor_sub] ?? '') : '';
        $values = ['name' => $actor !== '' ? $actor : $this->messages->format($locale, 'realtime.someone'), 'task' => (string) ($data['title'] ?? ''), 'count' => $count, 'workspace' => (string) ($workspace['name'] ?? '')];
        $base = rtrim((string) config('app.url'), '/');
        $slug = (string) ($workspace['slug'] ?? '');

        return [
            'subject' => $this->messages->format($locale, "mail.kind.{$row->kind}", $values),
            'heading' => $this->messages->format($locale, "mail.kind.{$row->kind}", $values),
            'context' => $this->messages->format($locale, 'mail.context', $values),
            'excerpt' => isset($data['excerpt']) ? (string) $data['excerpt'] : null,
            'cta_label' => $this->messages->format($locale, 'mail.open'),
            'cta_url' => match (true) {
                $row->task_id !== null => "{$base}/w/{$slug}?task={$row->task_id}",
                self::projectOf($row) !== null => $base.ProjectLine::path((string) $row->kind, $slug, (string) self::projectOf($row), $data),
                str_starts_with((string) $row->kind, 'export_') => "{$base}/w/{$slug}/settings/import-export",
                default => "{$base}/w/{$slug}/inbox",
            },
            'settings_label' => $this->messages->format($locale, 'mail.settings'),
            'settings_url' => "{$base}/w/{$slug}/settings/notifications",
            'footer' => $this->messages->format($locale, 'mail.footer'),
            'locale' => $locale,
        ];
    }

    /** Still a member, and (for a task or project) still allowed to see it — it may have turned private since. */
    private function stillSees(string $sub, string $workspaceId, ?string $taskId, ?string $projectId = null): bool
    {
        return $this->member->run($sub, $workspaceId, fn (WorkspaceContext $ctx): bool => ($taskId === null || $this->tasks->roleForId($ctx, $taskId) !== null)
            && ($projectId === null || $this->projects->roleFor($ctx, $projectId) !== null)) === true;
    }

    /** M6.3 N6, M6.6 E1: the project a status or message line is about. */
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

    /**
     * When the person's quiet hours end, if they are in them now (e-mail waits; the Inbox does not).
     *
     * @param  array{enabled: bool, from: string, to: string}  $quiet
     */
    private function quietUntil(array $quiet, DateTimeZone $zone, DateTimeImmutable $now): ?DateTimeImmutable
    {
        if (! $quiet['enabled']) {
            return null;
        }
        $local = $now->setTimezone($zone);
        $time = $local->format('H:i');
        $from = $quiet['from'];
        $to = $quiet['to'];
        $inside = $from <= $to ? ($time >= $from && $time < $to) : ($time >= $from || $time < $to);
        if (! $inside) {
            return null;
        }
        [$h, $m] = array_map('intval', explode(':', $to));
        $end = $local->setTime($h, $m);
        if ($end <= $local) {
            $end = $end->modify('+1 day');
        }

        return $end->setTimezone(new DateTimeZone('UTC'));
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Application\Queries\OutOfOffice;
use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Notifications\Application\Queries\Inbox;
use App\Modules\Notifications\Application\Queries\NotificationSettings;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Notifications\Domain\MailRejected;
use App\Modules\Tasks\Application\Queries\MyDay;
use App\Modules\Tenancy\Application\Queries\AllMembers;
use App\Modules\Tenancy\Application\Queries\AsPerson;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The summary e-mail — spec 10, Figma 117:8741; M6.7 I4, Figma 136:16693 and 146:25502 — daily or weekly
 * as the person chose, at their hour, in their language, from all of their workspaces — overdue,
 * due today (this week), newly assigned to me, mentions, and status updates of the projects I
 * follow. Daily on the work days, weekly on the first work day of the week; once per local day
 * (digest_runs); never while away (unless they asked to keep it); nothing when there is nothing
 * to say. ventMail's template `venttask_digest` (the weekly one is configurable, H41) — the
 * variables of the first version are all still sent, the new ones only add (template_version 2).
 */
final class SendDigests
{
    /** Lines per section, and in the legacy `tasks` list. */
    private const LIST = 20;

    public function __construct(
        private readonly Mailer $mailer,
        private readonly NotificationSettings $settings,
        private readonly AccountSettings $accounts,
        private readonly MyWorkspaces $workspaces,
        private readonly MyDay $day,
        private readonly Inbox $inbox,
        private readonly ProfileNames $names,
        private readonly AsPerson $person,
        private readonly Messages $messages,
        private readonly AllMembers $members,
        private readonly OutOfOffice $away,
    ) {}

    /** @param  ConnectionInterface  $db  the owner connection (every account), or a scoped one */
    public function run(ConnectionInterface $db, DateTimeImmutable $now): int
    {
        $sent = 0;
        foreach ($this->members->subs($db) as $sub) {
            $settings = $this->settings->of($sub);
            if (! $settings['digest']['enabled']) {
                continue;
            }
            // M6.1: no summary while away (unless the person asked to keep it).
            if (($this->away->routing($sub, $now)['pause_digest'] ?? false) === true) {
                continue;
            }
            $weekly = $settings['digest']['frequency'] === 'weekly';
            $local = $now->setTimezone($this->zone($sub));
            if (! self::due($settings, $local)) {
                continue;
            }
            $email = $this->accounts->email($sub);
            $date = $local->format('Y-m-d');
            $first = $db->affectingStatement('insert into digest_runs (sub, local_date, ran_at, frequency) values (?, ?, now(), ?) on conflict do nothing', [$sub, $date, $weekly ? 'weekly' : 'daily']);
            if ($first === 0 || $email === null) {
                continue; // already done today (another worker), or nowhere to send it
            }
            $locale = $this->accounts->locale($sub);
            $variables = $this->compose($sub, $locale, $local, $weekly, $settings['digest']['time'], $settings['events']);
            $db->table('digest_runs')->where('sub', $sub)->where('local_date', $date)->update(['tasks' => min(32767, $variables === null ? 0 : (int) $variables['count'])]);
            if ($variables === null) {
                continue; // nothing to say
            }
            unset($variables['count']);
            $template = $weekly ? (string) config('venttask.digest.weekly_template', 'venttask_digest') : 'venttask_digest';
            try {
                $this->mailer->send($template, $email, $locale, $variables, "digest:{$sub}:{$date}");
            } catch (MailRejected) {
                continue; // refused for good: today's run stays recorded, so it is not tried again every hour
            } catch (Throwable $e) {
                // Not done after all: the next run this hour tries again (same Idempotency-Key); the others go on.
                $db->table('digest_runs')->where('sub', $sub)->where('local_date', $date)->delete();
                Log::warning('mail.digest_failed', ['event' => 'mail.digest_failed', 'sub' => $sub, 'error' => $e::class]);

                continue;
            }
            $sent++;
        }

        return $sent;
    }

    /**
     * M6.10 extra 6 (Figma 160:26609 "Send test notification"): a preview of this person's summary,
     * now, to their own address through ventMail (the Null driver logs it) — whatever the schedule,
     * frequency or away status; with nothing to say, a short preview that says so. Never recorded in
     * digest_runs. False: no address, or ventMail refused it for good.
     */
    public function preview(string $sub, DateTimeImmutable $now): bool
    {
        $email = $this->accounts->email($sub);
        if ($email === null) {
            return false;
        }
        $settings = $this->settings->of($sub);
        $weekly = $settings['digest']['frequency'] === 'weekly';
        $local = $now->setTimezone($this->zone($sub));
        $locale = $this->accounts->locale($sub);
        $variables = $this->compose($sub, $locale, $local, $weekly, $settings['digest']['time'], $settings['events'], true);
        unset($variables['count']);
        $template = $weekly ? (string) config('venttask.digest.weekly_template', 'venttask_digest') : 'venttask_digest';
        try {
            $this->mailer->send($template, $email, $locale, $variables, 'digest-preview:'.$sub.':'.$now->format('YmdHi'));
        } catch (MailRejected) {
            return false;
        }

        return true;
    }

    /**
     * The template's variables in the person's language, or null when there is nothing to say.
     *
     * @param  array<string, array{app: bool, email: bool, digest: bool, push: bool}>  $events
     * @return ($preview is true ? array<string, scalar|null> : array<string, scalar|null>|null)
     */
    private function compose(string $sub, string $locale, DateTimeImmutable $local, bool $weekly, string $time, array $events, bool $preview = false): ?array
    {
        // M6.10 (Figma 160:26332): only the events ticked in the Digest column; never a muted project's lines.
        $in = fn (string $group): bool => (bool) ($events[$group]['digest'] ?? false);
        $memberships = $this->workspaces->handle($sub);
        [$blocks, $lines] = $this->person->run($sub, fn (): array => [
            $this->day->handle($sub, $memberships)['blocks'],
            $this->inbox->handle($sub, $memberships, null, 'all', null, 100)['items'],
        ]);
        $since = $local->modify($weekly ? '-7 days' : '-1 day');
        $recent = array_values(array_filter($lines, fn (array $l): bool => new DateTimeImmutable((string) $l['created_at']) >= $since && ! ($l['muted'] ?? false)));

        $overdue = $in('due') ? $blocks['overdue'] : [];
        $due = $in('due') ? array_values(array_filter($blocks['today'], fn (array $t): bool => ! ($t['completed'] ?? false))) : [];
        if ($weekly && $in('due')) {
            $due = [...$due, ...array_values(array_filter($blocks['next'] ?? [], fn (array $t): bool => ! ($t['completed'] ?? false)))];
        }
        // A task already listed as due or overdue is not listed again as newly assigned.
        $listed = array_flip(array_map(fn (array $t): string => (string) $t['id'], [...$overdue, ...$due]));
        $assigned = $in('assigned') ? array_values(array_filter($recent, fn (array $l): bool => $l['kind'] === 'assigned' && $l['task'] !== null && ! isset($listed[$l['task']['id']]) && ! $l['task']['completed'])) : [];
        $mentions = $in('mentioned') ? array_values(array_filter($recent, fn (array $l): bool => in_array($l['kind'], ['mentioned', 'post_mentioned', 'doc_mentioned'], true))) : [];
        $status = $in('status') ? array_values(array_filter($recent, fn (array $l): bool => $l['kind'] === 'status_update' && $l['project'] !== null)) : [];
        // Every other ticked event (comments, approvals, messages, form responses, …): one line each, as its notification says it.
        $own = ['assigned', 'mentioned', 'post_mentioned', 'doc_mentioned', 'status_update', 'due_today', 'due_tomorrow', 'overdue'];
        $updates = array_values(array_filter($recent, fn (array $l): bool => ! in_array($l['kind'], $own, true) && $in(NotificationSettings::KIND_GROUP[$l['kind']] ?? 'followed')));
        $count = count($overdue) + count($due) + count($assigned) + count($mentions) + count($status) + count($updates);
        if ($count === 0 && ! $preview) {
            return null;
        }

        $m = fn (string $key, array $values = []): string => $this->messages->format($locale, $key, $values);
        $day = fn (string $iso): int => (new DateTimeImmutable($iso.' 00:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $sections = [
            'overdue' => array_map(fn (array $t): string => $t['due_date'] !== null ? $m('notify.digest.task_dated', ['task' => (string) $t['title'], 'date' => $day((string) $t['due_date'])]) : (string) $t['title'], $overdue),
            'due' => array_map(fn (array $t): string => $weekly && $t['due_date'] !== null ? $m('notify.digest.task_day', ['task' => (string) $t['title'], 'date' => $day((string) $t['due_date'])]) : (string) $t['title'], $due),
            'assigned' => array_map(fn (array $l): string => (string) $l['task']['title'], $assigned),
            'mentions' => array_map(fn (array $l): string => (string) ($l['task']['title'] ?? $l['project']['name'] ?? ''), $mentions),
            'status' => array_map(fn (array $l): string => $m('notify.digest.status_line', [
                'project' => (string) $l['project']['name'], 'status' => (string) ($l['status'] ?? ''), 'name' => (string) ($l['actor']['name'] ?? ''),
                'date' => $day(substr((string) $l['created_at'], 0, 10)),
            ]), $status),
            'updates' => array_map(fn (array $l): string => $m("mail.kind.{$l['kind']}", [
                'name' => (string) ($l['actor']['name'] ?? $m('realtime.someone')), 'task' => (string) ($l['task']['title'] ?? $l['project']['name'] ?? ''),
                'count' => 1, 'file' => (string) ($l['excerpt'] ?? ''),
            ]), $updates),
        ];
        $variables = [];
        $legacy = [];
        foreach ($sections as $key => $items) {
            $heading = $items === [] ? null : $m("notify.digest.section.{$key}", ['count' => count($items), 'weekly' => $weekly ? 'yes' : 'no']);
            $variables["{$key}_heading"] = $heading;
            $variables["{$key}_lines"] = implode("\n", array_slice($items, 0, self::LIST));
            if ($heading !== null) {
                $legacy = [...$legacy, $heading, ...array_slice($items, 0, self::LIST)];
            }
        }
        $base = rtrim((string) config('app.url'), '/');
        $slug = (string) ($memberships[0]['slug'] ?? '');
        $start = $local->format('Y-m-d');
        $name = $this->names->of([$sub])[$sub] ?? '';
        $workspaces = count($memberships);

        return [
            // The first template's variables (H4), all still sent: `tasks` carries every section as plain lines.
            'subject' => $weekly ? $m('notify.digest.subject_weekly', ['start' => $day($start), 'end' => $day($local->modify('+6 days')->format('Y-m-d'))]) : $m('notify.digest.subject_daily', ['count' => $count]),
            'heading' => $weekly ? $m('notify.digest.heading_weekly', ['start' => $day($start), 'end' => $day($local->modify('+6 days')->format('Y-m-d'))]) : $m('mail.digest.heading'),
            'summary' => $preview ? $m('notify.digest.preview', ['count' => $count]) : $m($weekly ? 'notify.digest.greeting_weekly' : 'notify.digest.greeting_daily', ['name' => $name, 'workspaces' => $workspaces]),
            'tasks' => implode("\n", array_slice($legacy, 0, self::LIST)),
            'more' => count($legacy) > self::LIST ? $m('mail.digest.more', ['count' => count($legacy) - self::LIST]) : null,
            'cta_label' => $m('mail.digest.open'),
            'cta_url' => "{$base}/w/{$slug}",
            'settings_label' => $m('mail.settings'),
            'settings_url' => "{$base}/w/{$slug}/settings/notifications",
            'footer' => $m('mail.footer'),
            'locale' => $locale,
            // M6.7 I4 (H41): the new, optional variables — a template that does not know them ignores them.
            'template_version' => '2',
            'period' => $weekly ? 'weekly' : 'daily',
            'schedule' => $weekly ? $m('notify.digest.schedule_weekly', ['day' => $day($start), 'time' => $time]) : $m('notify.digest.schedule_daily', ['time' => $time]),
            ...$variables,
            'count' => $count,
        ];
    }

    /**
     * Whether the summary is due in this half hour of the person's day (the scheduler runs every 30
     * minutes; digest_runs makes it once a day): daily on the work days, weekly on the chosen weekday
     * (none chosen: the first work day of the week). M6.10, Figma 160:26564.
     *
     * @param  array{digest: array{time: string, frequency: string, weekday?: int|null}, workdays: list<int>}  $settings
     */
    public static function due(array $settings, DateTimeImmutable $local): bool
    {
        $workdays = $settings['workdays'] !== [] ? $settings['workdays'] : [1, 2, 3, 4, 5, 6, 7];
        $today = (int) $local->format('N');
        $weekday = $settings['digest']['weekday'] ?? null;
        $onDay = $settings['digest']['frequency'] === 'weekly' ? $today === (is_int($weekday) ? $weekday : min($workdays)) : in_array($today, $workdays, true);
        $slot = $local->format('H').':'.((int) $local->format('i') >= 30 ? '30' : '00');

        return $onDay && $slot === $settings['digest']['time'];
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

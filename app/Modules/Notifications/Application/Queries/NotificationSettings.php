<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * An account's notification settings (spec 10, Figma 117:8741; M6.7 Figma 136:16693; M6.10 Figma 160:26327): per kind of
 * event in-app, e-mail and browser push (and the legacy digest flag); the summary e-mail's
 * frequency (off / daily / weekly) and hour; quiet hours and work days (no e-mail, no push — the
 * Inbox still collects). Defaults as designed.
 */
final class NotificationSettings
{
    /** Event groups as the settings list them; each notification kind belongs to one. */
    public const GROUPS = ['assigned', 'mentioned', 'commented', 'followed', 'due', 'invited', 'files', 'import', 'approvals', 'reminders', 'status', 'messages'];

    public const KIND_GROUP = [
        'assigned' => 'assigned', 'mentioned' => 'mentioned', 'commented' => 'commented',
        'completed' => 'followed', 'reopened' => 'followed', 'due_changed' => 'followed',
        'due_today' => 'due', 'due_tomorrow' => 'due', 'overdue' => 'due',
        'approval_approved' => 'approvals', 'approval_changes_requested' => 'approvals', 'approval_rejected' => 'approvals', 'reminder' => 'reminders',
        'status_update' => 'status', 'status_reminder' => 'status',
        // M6.6 E1: a project's messages (a mention in one is a mention).
        'project_post' => 'messages', 'post_reply' => 'messages', 'post_mentioned' => 'mentioned',
        // M6.13 (H57 4): a mention in a project doc is a mention, too.
        'doc_mentioned' => 'mentioned',
        // M6.6 E3: a new response to one of the project's public forms.
        'form_submitted' => 'messages',
        'invited' => 'invited', 'file_infected' => 'files', 'post_file_infected' => 'files', 'doc_file_infected' => 'files', 'import_finished' => 'import', 'import_failed' => 'import', 'export_ready' => 'import', 'export_failed' => 'import', 'project_export_ready' => 'import', 'project_export_failed' => 'import',
        // M7.7 (ADR-0021): a webhook endpoint switched off — with the workspace's integrations (import & export).
        'webhook_failing' => 'import', 'webhook_orphaned' => 'import',
        // M7.8 (ADR-0022): a paused automation rule goes with the integrations, as a webhook does; a
        // rule's "Notify" line with the followed tasks (no new settings row — HUMAN-QUEUE).
        'automation_paused' => 'import', 'automation_notice' => 'followed',
    ];

    /**
     * M6.10 (Figma 160:26332 dev note 1): the settings' two groups, in the order the matrix shows them.
     * The Figma's twelve rows follow the code's event list ("the code wins").
     */
    public const SECTIONS = [
        'tasks' => ['assigned', 'mentioned', 'commented', 'followed', 'due', 'reminders'],
        'projects' => ['approvals', 'status', 'messages', 'invited', 'files', 'import'],
    ];

    /**
     * M6.10 (Figma 160:26332): the Inbox is always on — it is the source of truth — for every event
     * (before: only mentions and assignments, Figma 136:16693).
     */
    public const INBOX_ALWAYS = self::GROUPS;

    public const FREQUENCIES = ['daily', 'weekly'];

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * M6.10 (Figma 160:26327): the Inbox (always), this person's browsers (push) and the summary
     * e-mail — digest: the event's lines go into it. Closing review I4 (owner decision 2026-12-01: it stays; HUMAN-QUEUE
     * H67): the immediate e-mail per event stays as it was in production (`email`, the /v1 contract),
     * shown as its own column — a deviation from Figma 160:26327.
     *
     * @return array{events: array<string, array{app: bool, email: bool, digest: bool, push: bool}>, digest: array{enabled: bool, time: string, days: list<int>, frequency: string, weekday: int|null}, quiet: array{enabled: bool, from: string, to: string}, reminders: array{day_before: bool, on_due: bool}, workdays: list<int>, more: array{follow_own_projects: bool, own_actions: bool}}
     */
    public static function defaults(): array
    {
        // Figma 160:26332's defaults: push for what needs me now, the digest for what can wait; the
        // immediate e-mail keeps its production defaults (M2.4 / M6.7, closing review I4).
        $on = fn (bool $email, bool $push, bool $digest): array => ['app' => true, 'email' => $email, 'digest' => $digest, 'push' => $push];

        return [
            'events' => [
                'assigned' => $on(true, true, true), 'mentioned' => $on(true, true, true), 'commented' => $on(true, false, true), 'followed' => $on(false, false, false),
                'due' => $on(false, true, true), 'reminders' => $on(false, true, false),
                // M6.2: an approval asked of me and the decision on mine; M6.3 N6: status updates of the projects I follow.
                'approvals' => $on(true, true, true), 'status' => $on(true, false, true),
                // M6.6 E1 / E3: posts and replies in the projects I follow, new form responses.
                'messages' => $on(true, false, true),
                'invited' => $on(true, false, false), 'files' => $on(true, true, false), 'import' => $on(true, false, false),
            ],
            // M6.2 T8 (Figma 138:19620): automatic reminders on tasks assigned to me, at 09:00 my time. Off unless chosen.
            'reminders' => ['day_before' => false, 'on_due' => false],
            // M6.7 I4: daily or weekly. `days` is kept for the /v1 contract only. M6.10 (Figma 160:26564):
            // the time in 30-minute steps; the weekly one on `weekday` (ISO; null = the first work day).
            'digest' => ['enabled' => true, 'time' => '08:00', 'days' => [1, 2, 3, 4, 5], 'frequency' => 'daily', 'weekday' => null],
            'quiet' => ['enabled' => true, 'from' => '20:00', 'to' => '07:00'],
            // M6.7 E5: ISO days (1 = Monday). Outside them the push waits (quiet all day); the daily summary comes on these days.
            'workdays' => [1, 2, 3, 4, 5],
            // M6.10 extra 6 (Figma 160:26609): the projects I create count as followed; my own actions tell me nothing.
            'more' => ['follow_own_projects' => true, 'own_actions' => false],
        ];
    }

    /** @return array{events: array<string, array{app: bool, email: bool, digest: bool, push: bool}>, digest: array{enabled: bool, time: string, days: list<int>, frequency: string, weekday: int|null}, quiet: array{enabled: bool, from: string, to: string}, reminders: array{day_before: bool, on_due: bool}, workdays: list<int>, more: array{follow_own_projects: bool, own_actions: bool}} */
    public function of(string $sub): array
    {
        $saved = $this->db->table('notification_preferences')->where('sub', $sub)->value('settings');
        $settings = is_string($saved) ? (json_decode($saved, true) ?: []) : [];
        // Before M6.10 the digest column was never shown: a stored per-event `digest` is a leftover, not a choice.
        if (($settings['matrix'] ?? 1) < 2 && is_array($settings['events'] ?? null)) {
            foreach ($settings['events'] as $group => $channels) {
                if (is_array($channels)) {
                    unset($settings['events'][$group]['digest']);
                }
            }
        }
        unset($settings['matrix']);
        // Before M6.7 the digest's days were the only "days": they become the work days until chosen.
        if (! isset($settings['workdays']) && is_array($settings['digest']['days'] ?? null) && $settings['digest']['days'] !== []) {
            $settings['workdays'] = array_values(array_map('intval', $settings['digest']['days']));
        }
        $merged = self::merge(self::defaults(), $settings);
        // Closing review I1: a time saved before the 30-minute grid (e.g. 08:15) reads as its half hour (08:00).
        $merged['digest']['time'] = self::halfHour((string) $merged['digest']['time']);
        foreach (self::INBOX_ALWAYS as $group) {
            $merged['events'][$group]['app'] = true;
        }

        return $merged;
    }

    /**
     * An "H:i" time floored to its half hour ("08:15" → "08:00", "08:45" → "08:30"); the summary is
     * sent on the 30-minute grid (M6.10, Figma 160:26564). Anything unreadable reads as the default.
     */
    public static function halfHour(string $time): string
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)/', $time, $m) !== 1) {
            return self::defaults()['digest']['time'];
        }

        return $m[1].':'.((int) $m[2] >= 30 ? '30' : '00');
    }

    /** @return array{app: bool, email: bool, digest: bool, push: bool} */
    public function forKind(string $sub, string $kind): array
    {
        return $this->of($sub)['events'][self::KIND_GROUP[$kind] ?? 'followed'];
    }

    /**
     * Saved settings over $base: nested maps merge, but a list (the digest's days) is replaced
     * whole — [1, 3] means Monday and Wednesday, not [1, 3] laid over the weekdays.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    public static function merge(array $base, array $over): array
    {
        foreach ($over as $key => $value) {
            $base[$key] = is_array($value) && ! array_is_list($value) && isset($base[$key]) && is_array($base[$key]) ? self::merge($base[$key], $value) : $value;
        }

        return $base;
    }
}

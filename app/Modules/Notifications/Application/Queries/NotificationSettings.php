<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * An account's notification settings (spec 10, Figma 117:8741): per kind of event in-app, e-mail
 * and daily digest; the digest's time and days; quiet hours (no e-mail). Defaults as designed.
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
        // M6.6 E3: a new response to one of the project's public forms.
        'form_submitted' => 'messages',
        'invited' => 'invited', 'file_infected' => 'files', 'import_finished' => 'import', 'import_failed' => 'import', 'export_ready' => 'import', 'export_failed' => 'import',
    ];

    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return array{events: array<string, array{app: bool, email: bool, digest: bool}>, digest: array{enabled: bool, time: string, days: list<int>}, quiet: array{enabled: bool, from: string, to: string}, reminders: array{day_before: bool, on_due: bool}} */
    public static function defaults(): array
    {
        $on = fn (bool $email, bool $digest = false): array => ['app' => true, 'email' => $email, 'digest' => $digest];

        return [
            'events' => [
                'assigned' => $on(true), 'mentioned' => $on(true), 'commented' => $on(true), 'followed' => $on(false),
                'due' => $on(false, true), 'invited' => $on(true), 'files' => $on(true), 'import' => $on(true),
                // M6.2: a decision on my approval request; my own reminders (e-mail is opt-in).
                'approvals' => $on(true), 'reminders' => $on(false),
                // M6.3 N6: status updates of the projects I follow, and the weekly reminder to post one.
                'status' => $on(true),
                // M6.6 E1: new posts in the projects I follow and replies in my threads.
                'messages' => $on(true),
            ],
            // M6.2 T8 (Figma 138:19620): automatic reminders on tasks assigned to me, at 09:00 my time. Off unless chosen.
            'reminders' => ['day_before' => false, 'on_due' => false],
            'digest' => ['enabled' => true, 'time' => '08:00', 'days' => [1, 2, 3, 4, 5]],
            'quiet' => ['enabled' => true, 'from' => '20:00', 'to' => '07:00'],
        ];
    }

    /** @return array{events: array<string, array{app: bool, email: bool, digest: bool}>, digest: array{enabled: bool, time: string, days: list<int>}, quiet: array{enabled: bool, from: string, to: string}, reminders: array{day_before: bool, on_due: bool}} */
    public function of(string $sub): array
    {
        $saved = $this->db->table('notification_preferences')->where('sub', $sub)->value('settings');
        $settings = is_string($saved) ? (json_decode($saved, true) ?: []) : [];

        return self::merge(self::defaults(), $settings);
    }

    /** @return array{app: bool, email: bool, digest: bool} */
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

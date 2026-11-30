<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use Illuminate\Database\ConnectionInterface;

/** The person's notification settings, their Inbox and their push devices, for the personal data export. */
final class NotificationData implements PersonalDataSource
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function section(): string
    {
        return 'notifications';
    }

    public function for(string $sub): array
    {
        $settings = $this->db->table('notification_preferences')->where('sub', $sub)->value('settings');

        return [
            'settings' => is_string($settings) ? json_decode($settings, true) : null,
            'inbox' => array_map(fn (object $r): array => ['kind' => (string) $r->kind, 'task_id' => $r->task_id === null ? null : trim((string) $r->task_id), 'read' => $r->read_at !== null, 'created_at' => (string) $r->created_at],
                $this->db->select('select kind, task_id, read_at, created_at from notifications where sub = ? order by created_at', [$sub])),
            // M6.7 E5: the browsers that take a push — when, and in which language (the endpoint itself is the browser's secret).
            'push_devices' => array_map(fn (object $r): array => ['id' => (string) $r->id, 'locale' => (string) $r->locale, 'created_at' => (string) $r->created_at, 'last_used_at' => $r->last_used_at === null ? null : (string) $r->last_used_at],
                $this->db->select('select id, locale, created_at, last_used_at from push_subscriptions where sub = ? order by created_at', [$sub])),
        ];
    }
}

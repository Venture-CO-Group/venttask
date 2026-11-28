<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use Illuminate\Database\ConnectionInterface;

/** The person's notification settings and their Inbox, for the personal data export. */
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
        ];
    }
}

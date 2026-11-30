<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use DateTimeImmutable;
use DateTimeZone;

/** The /v1 shape of a reminder (T8): the moment in UTC; the client shows it in the person's zone. */
final class TaskReminderView
{
    /** @return array{id: string, task_id: string, remind_at: string, state: string, auto: bool} */
    public static function of(object $row): array
    {
        return [
            'id' => trim((string) $row->id),
            'task_id' => trim((string) $row->task_id),
            'remind_at' => (new DateTimeImmutable((string) $row->remind_at))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'state' => (string) $row->state,
            'auto' => (bool) $row->auto,
        ];
    }
}

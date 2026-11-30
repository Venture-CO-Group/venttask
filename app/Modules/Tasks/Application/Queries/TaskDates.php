<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Tasks\Domain\TaskRules;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * spec 23.2 T4: start_on <= the due day. An all-day due date is compared as it is; a timed one on
 * the day it has where the person is (a start on the 5th and a due at 00:30 on the 5th in Budapest
 * is a valid range there, while in UTC it is still the 4th).
 */
final class TaskDates
{
    public function __construct(private readonly UserClock $clock) {}

    public function dueDay(string $sub, ?string $dueOn, DateTimeInterface|string|null $dueAt): ?string
    {
        if ($dueOn !== null) {
            return $dueOn;
        }
        if ($dueAt === null) {
            return null;
        }
        $instant = $dueAt instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($dueAt) : new DateTimeImmutable($dueAt, new DateTimeZone('UTC'));

        return $instant->setTimezone($this->clock->timeZone($sub))->format('Y-m-d');
    }

    /** 422 start_after_due when the range is backwards. */
    public function check(string $sub, ?string $startOn, ?string $dueOn, DateTimeInterface|string|null $dueAt): void
    {
        $due = $this->dueDay($sub, $dueOn, $dueAt);
        if ($startOn !== null && $due !== null && $startOn > $due) {
            throw TaskRules::startAfterDue();
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;

/** "Today" and the week start of one person: their time zone and settings, not the server's. */
final class UserClock
{
    public function __construct(private readonly AccountSettings $settings) {}

    public function timeZone(string $sub): DateTimeZone
    {
        $zone = $this->settings->preferences($sub)['timezone'];

        return new DateTimeZone(in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC');
    }

    public function today(string $sub): DateTimeImmutable
    {
        // Carbon, so the application clock (and a frozen test clock) is the one asked.
        return CarbonImmutable::now($this->timeZone($sub))->startOfDay()->toDateTimeImmutable();
    }

    /** 0 Sunday … 1 Monday: the person's choice, else the language default (Formatter). */
    public function weekStart(string $sub, string $locale): int
    {
        $choice = $this->settings->preferences($sub)['weekStart'];

        return is_int($choice) ? $choice : ($locale === 'en' ? 0 : 1);
    }
}

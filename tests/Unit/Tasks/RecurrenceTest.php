<?php

declare(strict_types=1);

use App\Modules\Tasks\Domain\Recurrence;

// M3.5 (spec 8.4): the RRULE subset — the next occurrence strictly after a calendar date.
it('finds the next occurrence', function (string $rule, string $from, string $next) {
    expect(Recurrence::parse($rule)->after(new DateTimeImmutable($from))->format('Y-m-d'))->toBe($next);
})->with([
    'daily' => ['FREQ=DAILY', '2026-11-25', '2026-11-26'],
    'every 3 days' => ['FREQ=DAILY;INTERVAL=3', '2026-12-30', '2027-01-02'],
    'weekly, same weekday' => ['FREQ=WEEKLY', '2026-11-25', '2026-12-02'],
    'weekly on Wednesday, from a Monday' => ['FREQ=WEEKLY;BYDAY=WE', '2026-11-23', '2026-11-25'],
    'weekdays, Friday → Monday' => ['FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR', '2026-11-27', '2026-11-30'],
    'weekdays, Tuesday → Wednesday' => ['FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR', '2026-11-24', '2026-11-25'],
    'every 2 weeks on Mon and Thu, after Thu' => ['FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,TH', '2026-11-26', '2026-12-07'],
    'monthly on the 25th' => ['FREQ=MONTHLY;BYMONTHDAY=25', '2026-11-25', '2026-12-25'],
    'monthly on the 25th, from the 3rd' => ['FREQ=MONTHLY;BYMONTHDAY=25', '2026-11-03', '2026-11-25'],
    'monthly on the 31st in a short month' => ['FREQ=MONTHLY;BYMONTHDAY=31', '2027-01-31', '2027-02-28'],
    'monthly, same day' => ['FREQ=MONTHLY', '2026-12-15', '2027-01-15'],
    'monthly on the last Wednesday' => ['FREQ=MONTHLY;BYDAY=-1WE', '2026-11-25', '2026-12-30'],
    'monthly on the 2nd Tuesday' => ['FREQ=MONTHLY;BYDAY=2TU', '2026-11-10', '2026-12-08'],
    'yearly' => ['FREQ=YEARLY', '2026-11-25', '2027-11-25'],
    'yearly from 29 Feb' => ['FREQ=YEARLY', '2028-02-29', '2029-02-28'],
]);

it('stores a rule in one canonical form', function () {
    expect(Recurrence::parse('freq=weekly;byday=WE,MO,we')->toString())->toBe('FREQ=WEEKLY;BYDAY=MO,WE')
        ->and(Recurrence::parse('FREQ=MONTHLY;BYDAY=-1FR;INTERVAL=2')->toString())->toBe('FREQ=MONTHLY;INTERVAL=2;BYDAY=-1FR');
});

it('refuses everything outside the subset', function (string $rule) {
    Recurrence::parse($rule);
})->with(['', 'FREQ=HOURLY', 'FREQ=DAILY;COUNT=5', 'FREQ=DAILY;UNTIL=20270101', 'FREQ=WEEKLY;BYDAY=XX', 'FREQ=MONTHLY;BYDAY=5MO', 'FREQ=MONTHLY;BYMONTHDAY=32',
    'FREQ=DAILY;BYDAY=MO', 'FREQ=DAILY;INTERVAL=0', 'FREQ=DAILY;FREQ=WEEKLY', 'FREQ=MONTHLY;BYDAY=1MO;BYMONTHDAY=3', 'DAILY'])->throws(InvalidArgumentException::class);

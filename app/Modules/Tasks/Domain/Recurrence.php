<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A repeat rule (spec 8.4): the subset of RRULE (RFC 5545) the product offers —
 * daily; weekly on given weekdays; monthly on a day of the month or on the n-th / last weekday;
 * yearly — each with an optional INTERVAL. Parsing is strict: anything else is refused, so a
 * stored rule can always be understood again.
 */
final readonly class Recurrence
{
    private const DAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];

    /**
     * @param  list<int>  $weekdays  ISO weekdays (1 = Monday) for WEEKLY
     * @param  array{0: int, 1: int}|null  $nth  [n, ISO weekday] for MONTHLY by weekday; n = -1 is "last"
     */
    private function __construct(
        public string $freq,
        public int $interval,
        public array $weekdays,
        public ?int $monthDay,
        public ?array $nth,
    ) {}

    public static function parse(string $rule): self
    {
        $parts = [];
        foreach (explode(';', strtoupper(trim($rule))) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ($key === '' || $value === '' || isset($parts[$key]) || ! in_array($key, ['FREQ', 'INTERVAL', 'BYDAY', 'BYMONTHDAY'], true)) {
                throw new InvalidArgumentException('Unsupported recurrence rule.');
            }
            $parts[$key] = $value;
        }
        $freq = $parts['FREQ'] ?? '';
        $interval = isset($parts['INTERVAL']) ? (ctype_digit($parts['INTERVAL']) ? (int) $parts['INTERVAL'] : 0) : 1;
        if (! in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true) || $interval < 1 || $interval > 99) {
            throw new InvalidArgumentException('Unsupported recurrence rule.');
        }
        $weekdays = [];
        $monthDay = null;
        $nth = null;
        if ($freq === 'WEEKLY' && isset($parts['BYDAY'])) {
            foreach (explode(',', $parts['BYDAY']) as $day) {
                $weekdays[] = self::DAYS[$day] ?? throw new InvalidArgumentException('Unsupported recurrence rule.');
            }
            $weekdays = array_values(array_unique($weekdays));
            sort($weekdays);
        } elseif ($freq === 'MONTHLY' && isset($parts['BYDAY'])) {
            if (preg_match('/^(-1|[1-4])(MO|TU|WE|TH|FR|SA|SU)$/', $parts['BYDAY'], $m) !== 1 || isset($parts['BYMONTHDAY'])) {
                throw new InvalidArgumentException('Unsupported recurrence rule.');
            }
            $nth = [(int) $m[1], self::DAYS[$m[2]]];
        } elseif ($freq === 'MONTHLY' && isset($parts['BYMONTHDAY'])) {
            $monthDay = ctype_digit($parts['BYMONTHDAY']) ? (int) $parts['BYMONTHDAY'] : 0;
            if ($monthDay < 1 || $monthDay > 31) {
                throw new InvalidArgumentException('Unsupported recurrence rule.');
            }
        } elseif (isset($parts['BYDAY']) || isset($parts['BYMONTHDAY'])) {
            throw new InvalidArgumentException('Unsupported recurrence rule.');
        }

        return new self($freq, $interval, $weekdays, $monthDay, $nth);
    }

    /** The canonical text of the rule (what is stored). */
    public function toString(): string
    {
        $names = array_flip(self::DAYS);
        $rule = "FREQ={$this->freq}";
        if ($this->interval > 1) {
            $rule .= ";INTERVAL={$this->interval}";
        }
        if ($this->weekdays !== []) {
            $rule .= ';BYDAY='.implode(',', array_map(fn (int $d): string => $names[$d], $this->weekdays));
        }
        if ($this->nth !== null) {
            $rule .= ";BYDAY={$this->nth[0]}{$names[$this->nth[1]]}";
        }
        if ($this->monthDay !== null) {
            $rule .= ";BYMONTHDAY={$this->monthDay}";
        }

        return $rule;
    }

    /** The first occurrence strictly after $date (a calendar date; no time zone can move it). */
    public function after(DateTimeImmutable $date): DateTimeImmutable
    {
        $date = $date->setTime(0, 0);

        return match ($this->freq) {
            'DAILY' => $date->modify("+{$this->interval} day"),
            'WEEKLY' => $this->nextWeekly($date),
            'MONTHLY' => $this->nextMonthly($date),
            default => $this->nextYearly($date),
        };
    }

    private function nextWeekly(DateTimeImmutable $date): DateTimeImmutable
    {
        $days = $this->weekdays === [] ? [(int) $date->format('N')] : $this->weekdays;
        $today = (int) $date->format('N');
        foreach ($days as $day) {
            if ($day > $today) {
                return $date->modify('+'.($day - $today).' day'); // later in the same week
            }
        }
        // The first chosen weekday of the week that is `interval` weeks on.
        $monday = $date->modify('-'.($today - 1).' day')->modify("+{$this->interval} week");

        return $monday->modify('+'.($days[0] - 1).' day');
    }

    private function nextMonthly(DateTimeImmutable $date): DateTimeImmutable
    {
        $first = $date->modify('first day of this month');
        for ($i = 0; $i <= 48; $i++) {
            $month = $i === 0 ? $first : $first->modify('+'.($i * $this->interval).' month');
            $candidate = $this->nth !== null ? self::nthWeekday($month, $this->nth[0], $this->nth[1]) : self::dayOfMonth($month, $this->monthDay ?? (int) $date->format('j'));
            if ($candidate > $date) {
                return $candidate;
            }
        }

        return $date->modify('+1 month');
    }

    private function nextYearly(DateTimeImmutable $date): DateTimeImmutable
    {
        $year = (int) $date->format('Y') + $this->interval;
        $month = (int) $date->format('n');

        return self::dayOfMonth(new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)), (int) $date->format('j'));
    }

    /** The day of that month, or its last day when the month is shorter (the 31st in February). */
    private static function dayOfMonth(DateTimeImmutable $month, int $day): DateTimeImmutable
    {
        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), min($day, (int) $month->format('t')));
    }

    private static function nthWeekday(DateTimeImmutable $month, int $n, int $weekday): DateTimeImmutable
    {
        if ($n === -1) {
            $last = $month->modify('last day of this month');

            return $last->modify('-'.(((int) $last->format('N') - $weekday + 7) % 7).' day');
        }
        $offset = ($weekday - (int) $month->format('N') + 7) % 7;

        return $month->modify('+'.($offset + 7 * ($n - 1)).' day');
    }
}

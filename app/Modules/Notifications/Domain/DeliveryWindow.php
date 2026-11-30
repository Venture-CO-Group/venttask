<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain;

use DateTimeImmutable;
use DateTimeZone;

/**
 * When a person may be disturbed (spec 10, M6.7 E5, Figma 136:16693 dev note 2): not in their quiet
 * hours, not outside their work days (both in their own time zone), not during a running focus
 * phase (M6.4 U7). E-mail and browser push wait until then; the Inbox never waits.
 */
final class DeliveryWindow
{
    /**
     * The moment the person may be reached again, or null if they may be now.
     *
     * @param  array{enabled: bool, from: string, to: string}  $quiet
     * @param  list<int>  $workdays  ISO days (1 = Monday); empty = every day
     */
    public static function holdUntil(array $quiet, array $workdays, DateTimeZone $zone, DateTimeImmutable $now, ?DateTimeImmutable $focusUntil = null): ?DateTimeImmutable
    {
        $at = $now->setTimezone($zone);
        // Each step moves forward (to the next day, or to the end of the quiet hours): a week and a day is always enough.
        for ($i = 0; $i < 16; $i++) {
            if ($workdays !== [] && ! in_array((int) $at->format('N'), $workdays, true)) {
                $at = $at->modify('+1 day')->setTime(0, 0);

                continue;
            }
            $end = self::quietEnd($quiet, $at);
            if ($end === null) {
                break;
            }
            $at = $end;
        }
        $at = $at->setTimezone(new DateTimeZone('UTC'));
        if ($focusUntil !== null && $focusUntil > $at) {
            $at = $focusUntil->setTimezone(new DateTimeZone('UTC'));
        }

        return $at > $now ? $at : null;
    }

    /**
     * When the quiet hours end, if $local is inside them.
     *
     * @param  array{enabled: bool, from: string, to: string}  $quiet
     */
    private static function quietEnd(array $quiet, DateTimeImmutable $local): ?DateTimeImmutable
    {
        if (! $quiet['enabled'] || $quiet['from'] === $quiet['to']) {
            return null;
        }
        $time = $local->format('H:i');
        $from = $quiet['from'];
        $to = $quiet['to'];
        $inside = $from <= $to ? ($time >= $from && $time < $to) : ($time >= $from || $time < $to);
        if (! $inside) {
            return null;
        }
        [$h, $m] = array_map('intval', explode(':', $to));
        $end = $local->setTime($h, $m);

        return $end <= $local ? $end->modify('+1 day') : $end;
    }
}

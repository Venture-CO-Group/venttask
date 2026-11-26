<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use InvalidArgumentException;

/**
 * Fractional-index position keys (ADR-0004): a key between two neighbours, so a move writes one
 * row and nothing is renumbered. Keys are base-62 digits [0-9A-Za-z] (ASCII order = digit order)
 * compared byte-wise — the column is COLLATE "C". A key never ends in '0', so there is always
 * room below it; long runs of inserts at one spot grow the key slowly (a rebalance job can
 * shorten them later).
 */
final class FractionalIndex
{
    private const DIGITS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const BASE = 62;

    public static function between(?string $lower, ?string $upper): string
    {
        foreach ([$lower, $upper] as $key) {
            if ($key !== null && ($key === '' || preg_match('/^[0-9A-Za-z]*[1-9A-Za-z]$/', $key) !== 1)) {
                throw new InvalidArgumentException('Not a position key.');
            }
        }
        if ($lower !== null && $upper !== null && strcmp($lower, $upper) >= 0) {
            throw new InvalidArgumentException('The lower neighbour must sort before the upper one.');
        }

        return self::midpoint($lower ?? '', $upper);
    }

    /** A key strictly between $a ('' = start) and $b (null = end), not ending in '0'. */
    private static function midpoint(string $a, ?string $b): string
    {
        // Shared prefix: work on the first digit where they differ.
        if ($b !== null) {
            $n = 0;
            while ($n < strlen($b) && ($a[$n] ?? '0') === $b[$n]) {
                $n++;
            }
            if ($n > 0) {
                return substr($b, 0, $n).self::midpoint(substr($a, $n), substr($b, $n));
            }
        }

        $da = $a === '' ? 0 : self::value($a[0]);
        $db = $b === null ? self::BASE : self::value($b[0]);

        if ($db - $da > 1) {
            return self::DIGITS[intdiv($da + $db, 2)];
        }

        // Adjacent first digits: keep a's first digit and go one level deeper.
        if ($b !== null && strlen($b) > 1) {
            return $b[0];
        }

        return self::DIGITS[$da].self::midpoint(substr($a, 1), null);
    }

    private static function value(string $digit): int
    {
        return (int) strpos(self::DIGITS, $digit);
    }
}

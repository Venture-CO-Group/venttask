<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use InvalidArgumentException;

/**
 * Fractional-index position keys (ADR-0004): a key between two neighbours, so a move writes one
 * row and nothing is renumbered. Keys sort byte-wise (the columns are COLLATE "C") and use the
 * base-62 digits [0-9A-Za-z], whose ASCII order is their digit order.
 *
 * A key is an integer part plus an optional fraction (the scheme of rocicorp/fractional-indexing):
 * the integer's first character says how long it is ('a' = 2 characters, 'b' = 3, …; 'Z' = 2,
 * 'Y' = 3, … for the negative side). Adding at the end or the front — what almost every list does
 * — only counts the integer up or down, so a key stays 2–4 characters for hundreds of thousands
 * of items. Only repeated inserts at one and the same spot grow the fraction.
 */
final class FractionalIndex
{
    private const DIGITS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const BASE = 62;

    /** The smallest integer: nothing may be placed before it without a fraction. */
    private const SMALLEST = 'A00000000000000000000000000';

    public static function between(?string $lower, ?string $upper): string
    {
        if ($lower !== null) {
            self::validate($lower);
        }
        if ($upper !== null) {
            self::validate($upper);
        }
        if ($lower !== null && $upper !== null && strcmp($lower, $upper) >= 0) {
            throw new InvalidArgumentException('The lower neighbour must sort before the upper one.');
        }

        if ($lower === null) {
            if ($upper === null) {
                return 'a0';
            }
            $integer = self::integerPart($upper);
            $fraction = substr($upper, strlen($integer));
            if ($integer === self::SMALLEST) {
                return $integer.self::midpoint('', $fraction);
            }
            if (strcmp($integer, $upper) < 0) {
                return $integer;
            }
            $decremented = self::decrement($integer);
            if ($decremented === null) {
                throw new InvalidArgumentException('No key fits before the smallest one.');
            }

            return $decremented;
        }

        $integer = self::integerPart($lower);
        $fraction = substr($lower, strlen($integer));
        if ($upper === null) {
            return self::increment($integer) ?? $integer.self::midpoint($fraction, null);
        }

        $upperInteger = self::integerPart($upper);
        if ($integer === $upperInteger) {
            return $integer.self::midpoint($fraction, substr($upper, strlen($upperInteger)));
        }
        $incremented = self::increment($integer);
        if ($incremented !== null && strcmp($incremented, $upper) < 0) {
            return $incremented;
        }

        return $integer.self::midpoint($fraction, null);
    }

    /** The $index-th key (0-based) of a list numbered from scratch: what appending would give. */
    public static function nth(int $index): string
    {
        if ($index < 0) {
            throw new InvalidArgumentException('The index must not be negative.');
        }
        // 'a' + 1 digit holds 62 keys, 'b' + 2 digits 62², … — the integer part only.
        $head = ord('a');
        $width = 1;
        $capacity = self::BASE;
        while ($index >= $capacity) {
            $index -= $capacity;
            $head++;
            $width++;
            $capacity *= self::BASE;
            if ($head > ord('z')) {
                throw new InvalidArgumentException('Too many keys.');
            }
        }
        $digits = '';
        for ($i = 0; $i < $width; $i++) {
            $digits = self::DIGITS[$index % self::BASE].$digits;
            $index = intdiv($index, self::BASE);
        }

        return chr($head).$digits;
    }

    private static function validate(string $key): void
    {
        if ($key === self::SMALLEST || preg_match('/^[0-9A-Za-z]+$/', $key) !== 1) {
            throw new InvalidArgumentException('Not a position key.');
        }
        $integer = self::integerPart($key);
        if (str_ends_with(substr($key, strlen($integer)), '0')) {
            throw new InvalidArgumentException('Not a position key.');
        }
    }

    private static function integerLength(string $head): int
    {
        if ($head >= 'a' && $head <= 'z') {
            return ord($head) - ord('a') + 2;
        }
        if ($head >= 'A' && $head <= 'Z') {
            return ord('Z') - ord($head) + 2;
        }
        throw new InvalidArgumentException('Not a position key.');
    }

    private static function integerPart(string $key): string
    {
        $length = self::integerLength($key[0]);
        if ($length > strlen($key)) {
            throw new InvalidArgumentException('Not a position key.');
        }

        return substr($key, 0, $length);
    }

    /** The next integer, or null past the largest one ('z' + 26 × 'z'). */
    private static function increment(string $integer): ?string
    {
        $head = $integer[0];
        $digits = str_split(substr($integer, 1));
        for ($i = count($digits) - 1; $i >= 0; $i--) {
            $next = self::value($digits[$i]) + 1;
            if ($next < self::BASE) {
                $digits[$i] = self::DIGITS[$next];

                return $head.implode('', $digits);
            }
            $digits[$i] = '0';
        }
        // Carried out of every digit: one character longer (or across from the negative side).
        if ($head === 'Z') {
            return 'a0';
        }
        if ($head === 'z') {
            return null;
        }
        $newHead = chr(ord($head) + 1);
        if ($newHead > 'a') {
            $digits[] = '0';
        } else {
            array_pop($digits);
        }

        return $newHead.implode('', $digits);
    }

    /** The previous integer, or null below the smallest one. */
    private static function decrement(string $integer): ?string
    {
        $head = $integer[0];
        $digits = str_split(substr($integer, 1));
        for ($i = count($digits) - 1; $i >= 0; $i--) {
            $previous = self::value($digits[$i]) - 1;
            if ($previous >= 0) {
                $digits[$i] = self::DIGITS[$previous];

                return $head.implode('', $digits);
            }
            $digits[$i] = 'z';
        }
        if ($head === 'a') {
            return 'Zz';
        }
        if ($head === 'A') {
            return null;
        }
        $newHead = chr(ord($head) - 1);
        if ($newHead < 'Z') {
            $digits[] = 'z';
        } else {
            array_pop($digits);
        }

        return $newHead.implode('', $digits);
    }

    /** A fraction strictly between $a ('' = 0) and $b (null = 1), never ending in '0'. */
    private static function midpoint(string $a, ?string $b): string
    {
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
            return self::DIGITS[(int) round(($da + $db) / 2)];
        }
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

<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure\VentSec;

use InvalidArgumentException;
use stdClass;

/**
 * JSON Canonicalization Scheme (RFC 8785) for the subset ventSec signs: null, bool, string, list,
 * object and integers within I-JSON range (±(2^53−1)). Anything else — floats above all — throws,
 * never rounds: a rounded field would be other bytes than the ones ventSec signed.
 *
 * Vectors: tests/Fixtures/ventsec/{jcs,scan-verdict}.json, from ventSec's independent generator.
 * Objects come as stdClass (`json_decode(…, false)`) so that an empty `{}` and `[]` stay apart.
 * Ported from ventMail (VentSec module) — keep the two in step.
 */
final class Jcs
{
    private const MAX_SAFE_INTEGER = 9007199254740991;

    private const STRING_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;

    public static function canonicalize(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            $value === true => 'true',
            $value === false => 'false',
            is_int($value) => self::integer($value),
            is_string($value) => self::string($value),
            is_array($value) && array_is_list($value) => '['.implode(',', array_map(self::canonicalize(...), $value)).']',
            is_array($value) => self::object(self::members($value)),
            $value instanceof stdClass => self::object(self::members((array) $value)),
            default => throw new InvalidArgumentException('Not a canonicalisable JSON value: '.get_debug_type($value).'.'),
        };
    }

    private static function integer(int $value): string
    {
        if ($value > self::MAX_SAFE_INTEGER || $value < -self::MAX_SAFE_INTEGER) {
            throw new InvalidArgumentException('Integer outside the I-JSON range.');
        }

        return (string) $value;
    }

    private static function string(string $value): string
    {
        try {
            return json_encode($value, self::STRING_FLAGS);
        } catch (\JsonException) {
            throw new InvalidArgumentException('String is not valid UTF-8.');
        }
    }

    /**
     * @param  array<int|string, mixed>  $value
     * @return list<array{string, mixed}>
     */
    private static function members(array $value): array
    {
        $members = [];

        foreach ($value as $name => $member) {
            $members[] = [(string) $name, $member];
        }

        return $members;
    }

    /** @param list<array{string, mixed}> $members */
    private static function object(array $members): string
    {
        // Members are ordered by their UTF-16 code units (RFC 8785 3.2.3).
        foreach ($members as $i => [$name]) {
            if (! mb_check_encoding($name, 'UTF-8')) {
                throw new InvalidArgumentException('Member name is not valid UTF-8.');
            }

            $members[$i][] = (string) mb_convert_encoding($name, 'UTF-16BE', 'UTF-8');
        }

        usort($members, fn (array $a, array $b): int => strcmp($a[2], $b[2]));

        return '{'.implode(',', array_map(
            fn (array $m): string => self::string($m[0]).':'.self::canonicalize($m[1]),
            $members,
        )).'}';
    }
}

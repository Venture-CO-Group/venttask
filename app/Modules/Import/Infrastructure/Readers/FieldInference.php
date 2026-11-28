<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

use App\Modules\Import\Domain\Model\ImportedField;

/** A CSV has no types: a column's type is guessed from its values, and the wizard lets one change it. */
final class FieldInference
{
    private const MAX_OPTIONS = 25;

    /** @param  list<string>  $values  the column's cells */
    public static function field(string $key, string $name, array $values): ImportedField
    {
        $filled = array_values(array_filter($values, fn (string $v): bool => $v !== ''));
        if ($filled !== [] && array_filter($filled, fn (string $v): bool => self::number($v) === null) === []) {
            return new ImportedField($key, $name, 'number', inferred: true);
        }
        if ($filled !== [] && array_filter($filled, fn (string $v): bool => self::date($v) === null) === []) {
            return new ImportedField($key, $name, 'date', inferred: true);
        }
        $distinct = array_values(array_unique($filled));
        if ($distinct !== [] && count($distinct) <= self::MAX_OPTIONS && (count($distinct) <= 5 || count($distinct) * 2 <= count($filled))) {
            return new ImportedField($key, $name, 'select', $distinct, inferred: true);
        }

        return new ImportedField($key, $name, 'text', inferred: true);
    }

    /** "1 234,5", "-5.0", "12" → a float; anything else null. */
    public static function number(string $value): ?float
    {
        $clean = str_replace([' ', "\u{00A0}"], '', $value);
        if (preg_match('/^-?\d+([.,]\d+)?$/', $clean) !== 1) {
            return null;
        }

        return (float) str_replace(',', '.', $clean);
    }

    /** "2026-08-17", "2026.08.17", "2026-08-17T09:00:00Z" → "2026-08-17"; anything else null. */
    public static function date(string $value): ?string
    {
        if (preg_match('/^(\d{4})[-.\/](\d{2})[-.\/](\d{2})\.?(?:[T ].*)?$/', trim($value), $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return "{$m[1]}-{$m[2]}-{$m[3]}";
    }

    /** A day as an instant at its start, UTC — what a date-only "completed" or "created" means. */
    public static function instant(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T/', $value) === 1) {
            $time = strtotime($value);

            return $time === false ? null : gmdate('Y-m-d\TH:i:s\Z', $time);
        }
        $day = self::date($value);

        return $day === null ? null : "{$day}T00:00:00Z";
    }

    /** @return list<string> "a, b,c" → ["a", "b", "c"] */
    public static function list(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $v): bool => $v !== ''));
    }
}

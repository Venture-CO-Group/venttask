<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

/**
 * M5.6 S7: a CSV cell a spreadsheet would run as a formula is written as text (a leading
 * apostrophe). Shared by every CSV the app writes (project export, M6.4 time entries).
 */
final class SpreadsheetCell
{
    public static function safe(mixed $value): string
    {
        $value = (string) $value;

        // A plain negative number stays a number; anything else a spreadsheet would evaluate becomes text
        // (e.g. "-1+cmd|…" starts like a number but is a formula).
        if (preg_match('/^-\d+([.,]\d+)?$/', $value) === 1) {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    /**
     * One CSV document: UTF-8 with a BOM (Excel), every cell — the header too — neutralised.
     *
     * @param  list<string>  $header
     * @param  iterable<list<mixed>>  $rows
     * @param  string  $separator  "," — or ";" where the spreadsheet's locale wants it (hu)
     */
    public static function csv(array $header, iterable $rows, string $separator = ','): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }
        fputcsv($stream, array_map(self::safe(...), $header), $separator, '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, array_map(self::safe(...), $row), $separator, '"', '');
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return "\xEF\xBB\xBF".$csv;
    }
}

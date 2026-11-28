<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

use App\Modules\Import\Domain\ImportRefused;

/**
 * Text and CSV basics for every reader: the encoding (UTF-8, UTF-8 with BOM, or else
 * Windows-1250 — what Hungarian Excel writes), the delimiter, and rows with quoted newlines.
 */
final class TextFile
{
    public const MAX_BYTES = 50 * 1024 * 1024;

    private const DELIMITERS = [',', ';', "\t", '|'];

    /** @return array{0: string, 1: string} the text as UTF-8 and the encoding it was in */
    public static function decode(string $bytes): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw ImportRefused::tooLarge();
        }
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return [substr($bytes, 3), 'utf-8-bom'];
        }
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return [$bytes, 'utf-8'];
        }
        $text = @iconv('CP1250', 'UTF-8', $bytes);
        if ($text === false) {
            throw ImportRefused::unreadable();
        }

        return [$text, 'windows-1250'];
    }

    /** The delimiter that splits the header line into the most columns (quotes respected). */
    public static function delimiter(string $text): string
    {
        $firstLine = strtok($text, "\n") ?: '';
        $best = ',';
        $most = 1;
        foreach (self::DELIMITERS as $delimiter) {
            $count = count(str_getcsv($firstLine, $delimiter, '"', ''));
            if ($count > $most) {
                [$best, $most] = [$delimiter, $count];
            }
        }

        return $best;
    }

    /**
     * Rows keyed by the header; empty lines skipped, short rows padded, long rows cut.
     *
     * @return array{0: list<string>, 1: list<array<string, string>>}
     */
    public static function rows(string $text, string $delimiter): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw ImportRefused::unreadable();
        }
        fwrite($stream, $text);
        rewind($stream);
        $header = null;
        $rows = [];
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            if ($cells === [null]) {
                continue;
            }
            $cells = array_map(fn ($cell): string => trim((string) $cell), $cells);
            if ($header === null) {
                $header = self::uniqueHeader($cells);

                continue;
            }
            $cells = array_slice(array_pad($cells, count($header), ''), 0, count($header));
            $rows[] = array_combine($header, $cells);
        }
        fclose($stream);
        if ($header === null || $header === ['']) {
            throw ImportRefused::unreadable();
        }

        return [$header, $rows];
    }

    /**
     * @param  list<string>  $cells
     * @return list<string>
     */
    private static function uniqueHeader(array $cells): array
    {
        $seen = [];
        $header = [];
        foreach ($cells as $i => $name) {
            $name = $name === '' ? 'Column '.($i + 1) : $name;
            $seen[$name] = ($seen[$name] ?? 0) + 1;
            $header[] = $seen[$name] > 1 ? "{$name} ({$seen[$name]})" : $name;
        }

        return $header;
    }
}

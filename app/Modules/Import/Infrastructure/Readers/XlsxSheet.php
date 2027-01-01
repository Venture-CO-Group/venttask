<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

use App\Modules\Import\Domain\ImportRefused;
use DateTimeInterface;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;
use ZipArchive;

/**
 * The first sheet of an .xlsx as rows of text (ADR-0028). The only place that knows openspout. An
 * .xlsx is a zip from a stranger: what it unpacks to is checked before anything is read, and the
 * rows are read one by one up to a limit — a small file cannot fill the memory or the disk.
 */
final class XlsxSheet
{
    public const MAX_ROWS = 50_000;

    public const MAX_COLUMNS = 200;

    private const MAX_UNPACKED = 300 * 1024 * 1024;

    private const MAX_ENTRIES = 2_000;

    public static function looksLike(string $bytes): bool
    {
        return str_starts_with($bytes, "PK\x03\x04");
    }

    /** @return list<list<string>> the rows that hold something, their trailing empty cells cut */
    public static function rows(string $bytes, int $limit = self::MAX_ROWS): array
    {
        if (strlen($bytes) > TextFile::MAX_BYTES) {
            throw ImportRefused::tooLarge();
        }
        $path = tempnam(sys_get_temp_dir(), 'vtx');
        if ($path === false) {
            throw ImportRefused::unreadable();
        }

        try {
            file_put_contents($path, $bytes);
            self::checkUnpacked($path);

            return self::read($path, $limit);
        } catch (ImportRefused $e) {
            throw $e;
        } catch (Throwable) {
            throw ImportRefused::unreadable(); // broken zip or XML: the reason would name a path of ours
        } finally {
            @unlink($path);
        }
    }

    private static function checkUnpacked(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw ImportRefused::unreadable();
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw ImportRefused::tooLarge();
            }
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $total += (int) ($zip->statIndex($i)['size'] ?? 0);
                if ($total > self::MAX_UNPACKED) {
                    throw ImportRefused::tooLarge();
                }
            }
            if ($zip->locateName('xl/workbook.xml') === false) {
                throw ImportRefused::unreadable(); // a zip, not a workbook
            }
        } finally {
            $zip->close();
        }
    }

    /** @return list<list<string>> */
    private static function read(string $path, int $limit): array
    {
        $reader = new Reader;
        $reader->open($path);

        try {
            $rows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                /** @var Row $row */
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = array_map(self::text(...), array_slice($row->toArray(), 0, self::MAX_COLUMNS));
                    while ($cells !== [] && end($cells) === '') {
                        array_pop($cells);
                    }
                    if ($cells === []) {
                        continue;
                    }
                    if (count($rows) >= $limit) {
                        if ($limit >= self::MAX_ROWS) {
                            throw ImportRefused::tooLarge(); // never a silently shortened import
                        }

                        break;
                    }
                    $rows[] = array_values($cells);
                }

                break; // the board is the first sheet; updates, when exported, are on another one
            }

            return $rows;
        } finally {
            $reader->close();
        }
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('H:i:s') === '00:00:00' ? $value->format('Y-m-d') : $value->format('Y-m-d H:i'),
            is_bool($value) => $value ? '1' : '',
            is_float($value) => rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.'),
            is_int($value), is_string($value) => trim((string) $value),
            default => '',
        };
    }
}

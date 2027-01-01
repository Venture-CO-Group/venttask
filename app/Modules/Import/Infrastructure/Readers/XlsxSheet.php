<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

use App\Modules\Import\Domain\ImportRefused;
use DateTimeInterface;
use Illuminate\Support\Facades\File;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;
use ZipArchive;

/**
 * The first sheet of an .xlsx as rows of text (ADR-0028). The only place that knows openspout. An
 * .xlsx is a zip from a stranger, read in a container with little memory and a /tmp of 64 MB shared
 * by everyone: what it really unpacks to is measured before it is read (the sizes it states may
 * lie), rows, cells and text are counted while reading, and its temporary files live in a folder of
 * their own that always goes.
 */
final class XlsxSheet
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_ROWS = 50_000;

    public const MAX_COLUMNS = 200;

    /** With the file itself it fits into /tmp: openspout writes the shared texts there. */
    private const MAX_UNPACKED = 48 * 1024 * 1024;

    private const MAX_ENTRIES = 2_000;

    private const MAX_CELLS = 500_000;

    /** Cells looked at: a row may claim 16,384 columns and hold one. */
    private const MAX_VISITED = 5_000_000;

    private const MAX_TEXT = 32 * 1024 * 1024;

    private const FOLDER = 'vtxlsx-';

    public static function looksLike(string $bytes): bool
    {
        return str_starts_with($bytes, "PK\x03\x04");
    }

    /** @return list<list<string>> the rows that hold something, their trailing empty cells cut */
    public static function rows(string $bytes, int $limit = self::MAX_ROWS): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw ImportRefused::sheetTooLarge();
        }
        self::sweep();
        $folder = sys_get_temp_dir().'/'.self::FOLDER.getmypid().'-'.bin2hex(random_bytes(8));
        if (! @mkdir($folder, 0700)) {
            throw ImportRefused::unreadable();
        }

        try {
            $path = $folder.'/book.xlsx';
            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw ImportRefused::unreadable();
            }
            self::measure($path);

            return self::read($path, $folder, $limit);
        } catch (ImportRefused $e) {
            throw $e;
        } catch (Throwable) {
            throw ImportRefused::unreadable(); // broken zip or XML: the reason would name a path of ours
        } finally {
            File::deleteDirectory($folder);
        }
    }

    /** What a killed process left behind an hour ago or earlier. */
    private static function sweep(): void
    {
        foreach (glob(sys_get_temp_dir().'/'.self::FOLDER.'*', GLOB_ONLYDIR) ?: [] as $folder) {
            if ((int) @filemtime($folder) < time() - 3600) {
                File::deleteDirectory($folder);
            }
        }
    }

    /**
     * Unpacks every entry into nothing, counting its bytes, rows and cells: the size in the zip's
     * directory is only a claim, and openspout skips empty rows without telling.
     */
    private static function measure(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw ImportRefused::unreadable();
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw ImportRefused::sheetTooLarge();
            }
            if ($zip->locateName('xl/workbook.xml') === false) {
                throw ImportRefused::unreadable(); // a zip, not a workbook
            }
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stream = $zip->getStreamIndex($i);
                if ($stream === false) {
                    throw ImportRefused::unreadable();
                }
                [$rows, $cells, $rest] = [0, 0, ''];
                while (! feof($stream)) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $total += strlen($chunk);
                    // A tag cut in two by the end of a chunk is counted with the next one.
                    $chunk = $rest.$chunk;
                    $cut = strrpos($chunk, '<');
                    $rest = $cut !== false && strlen($chunk) - $cut < 64 ? substr($chunk, $cut) : '';
                    $chunk = substr($chunk, 0, strlen($chunk) - strlen($rest));
                    $rows += (int) preg_match_all('/<(?:\w+:)?row\b/', $chunk);
                    $cells += (int) preg_match_all('/<(?:\w+:)?c\b/', $chunk);
                    if ($total > self::MAX_UNPACKED || $rows > self::MAX_ROWS || $cells > self::MAX_CELLS) {
                        fclose($stream);

                        throw ImportRefused::sheetTooLarge();
                    }
                }
                fclose($stream);
            }
        } finally {
            $zip->close();
        }
    }

    /** @return list<list<string>> */
    private static function read(string $path, string $folder, int $limit): array
    {
        $options = new Options;
        $options->setTempFolder($folder);
        $reader = new Reader($options);

        try {
            $reader->open($path);
            $rows = [];
            [$visited, $text] = [0, 0];
            foreach ($reader->getSheetIterator() as $sheet) {
                /** @var Row $row */
                foreach ($sheet->getRowIterator() as $row) {
                    $values = $row->toArray();
                    $visited += count($values);
                    if ($visited > self::MAX_VISITED) {
                        throw ImportRefused::sheetTooLarge(); // never a silently shortened import
                    }
                    $cells = array_map(self::text(...), array_slice($values, 0, self::MAX_COLUMNS));
                    while ($cells !== [] && end($cells) === '') {
                        array_pop($cells);
                    }
                    if ($cells === []) {
                        continue;
                    }
                    $text += array_sum(array_map(strlen(...), $cells));
                    if ($text > self::MAX_TEXT) {
                        throw ImportRefused::sheetTooLarge();
                    }
                    $rows[] = array_values($cells);
                    if (count($rows) >= $limit) {
                        break;
                    }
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
            is_int($value) => (string) $value,
            // Control characters (a NUL above all) are nothing a database takes.
            is_string($value) => trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', mb_scrub($value, 'UTF-8'))),
            default => '',
        };
    }
}

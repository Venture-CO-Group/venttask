<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * A made-up monday.com "Export to Excel" (M8.1). The layout follows what is known of the real one;
 * a real export replaces it once the owner gives one (HUMAN-QUEUE H87).
 */
final class MondayExport
{
    public const HEADER = ['Name', 'Subitems', 'Owner', 'Status', 'Priority', 'Timeline - Start', 'Timeline - End', 'Budget', 'Tags', 'Notes', 'Launch day'];

    /** @return list<list<mixed>> */
    public static function board(string $heroStatus = 'Working on it'): array
    {
        $day = fn (string $d): DateTimeImmutable => new DateTimeImmutable($d);

        return [
            ['Website launch'],
            ['Everything for the new site'],
            ['This month'],
            self::HEADER,
            ['Hero copy', 'Draft, Review', 'Anna Kiss, Béla Nagy', $heroStatus, 'High', $day('2026-08-01'), $day('2026-08-17'), 1200, 'copy, urgent', 'Two versions.', $day('2026-09-01')],
            ['Subitems', 'Name', 'Owner', 'Status', 'Date'],
            ['', 'Draft', 'Béla Nagy', 'Done', $day('2026-08-05')],
            ['', 'Review', '', 'Stuck', ''],
            ['Logo', '', 'Anna Kiss', 'Done', 'Low', '', '', 300.5, '', '', ''],
            ['', '', '', '', '', '', '', 1500.5],
            ['Next month'],
            self::HEADER,
            ['SEO audit', '', '', '', 'High', '', $day('2026-10-02'), '', '', '', ''],
            ['Just a name'],
        ];
    }

    /** @param  list<list<mixed>>|null  $rows */
    public static function bytes(?array $rows = null): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'vtt');
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ($rows ?? self::board() as $row) {
            // A date is a number with a date format in an .xlsx, as Excel (and monday) writes it.
            $writer->addRow(new Row(array_map(fn (mixed $v): Cell => Cell::fromValue($v, $v instanceof DateTimeImmutable ? (new Style)->setFormat('yyyy-mm-dd') : null), $row)));
        }
        $writer->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}

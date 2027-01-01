<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

/**
 * The layout of monday.com's "Export to Excel", found by its shape (ADR-0028), not by its language:
 *
 *     Board name
 *     (description)
 *     Group name                       a row with the first cell only …
 *     Name | Subitems | Person | …     … followed by the header; the same header opens every group
 *     Item | …
 *     Subitems | Name | Owner | …      the subitems' own header, under their parent
 *          | Subitem | …               a subitem: its first cell is empty
 *          |  | | 12                   the group's summary row: no name anywhere
 */
final readonly class MondaySheet
{
    /**
     * @param  list<string>  $header
     * @param  list<string>  $subHeader  empty without subitems
     * @param  list<string>  $groups  in source order
     * @param  list<array{group: string, cells: array<string, string>, subitems: list<array<string, string>>}>  $items
     * @param  int  $unread  rows with something in them that are neither an item, a subitem nor a summary
     */
    private function __construct(
        public string $board,
        public string $description,
        public array $header,
        public array $subHeader,
        public array $groups,
        public array $items,
        public int $unread,
    ) {}

    /** @param  list<list<string>>  $rows */
    public static function from(array $rows): ?self
    {
        $rows = array_values(array_filter($rows, fn (array $r): bool => ! self::branding($r)));
        $start = self::firstHeader($rows);
        if ($start === null) {
            return null;
        }
        $raw = $rows[$start];
        $header = self::unique($raw);
        $titles = array_map(fn (array $r): string => $r[0], array_slice($rows, 0, $start));
        $group = (string) array_pop($titles);
        $groups = [$group];
        $items = [];
        $subHeader = [];
        $inSubitems = false;
        $unread = 0;
        for ($i = $start + 1, $n = count($rows); $i < $n; $i++) {
            $row = $rows[$i];
            $next = $rows[$i + 1] ?? null;
            if (count($row) === 1 && $next === $raw) { // the next group: its name, then the header again
                $group = $row[0];
                if (! in_array($group, $groups, true)) {
                    $groups[] = $group;
                }
                $inSubitems = false;
                $i++;

                continue;
            }
            if ($row[0] !== '') {
                if ($items !== [] && isset($row[1]) && MondayWords::subitems($row[0]) && ($next[0] ?? 'x') === '') {
                    $subHeader = self::unique($row);
                    $inSubitems = true;

                    continue;
                }
                $items[] = ['group' => $group, 'cells' => self::keyed($header, $row), 'subitems' => []];
                $inSubitems = false;

                continue;
            }
            if ($inSubitems && ($row[1] ?? '') !== '') {
                $items[count($items) - 1]['subitems'][] = self::keyed($subHeader, $row);

                continue;
            }
            // One row without a name closes a group (its sums). Another one is something we do not know.
            if ($next !== null && ! (count($next) === 1 && ($rows[$i + 2] ?? null) === $raw)) {
                $unread++;
            }
            $inSubitems = false;
        }

        return new self($titles[0] ?? '', $titles[1] ?? '', $header, $subHeader, $groups, $items, $unread);
    }

    /** @param  list<list<string>>  $rows */
    private static function firstHeader(array $rows): ?int
    {
        foreach ($rows as $i => $row) {
            if ($i > 10) {
                return null; // the board's name, its description and the first group come before it, no more
            }
            if (count($row) >= 2) {
                // A header is words in every cell, right under the group's name.
                return $i >= 2 && ! in_array('', $row, true) && count($rows[$i - 1]) === 1 ? $i : null;
            }
        }

        return null;
    }

    /** @param  list<string>  $row */
    private static function branding(array $row): bool
    {
        return count($row) === 1 && preg_match('/^powered by monday(\.com)?\b/i', $row[0]) === 1;
    }

    /**
     * @param  list<string>  $cells
     * @return list<string>
     */
    private static function unique(array $cells): array
    {
        $seen = [];
        $out = [];
        foreach ($cells as $i => $name) {
            $name = $name === '' ? 'Column '.($i + 1) : $name;
            $seen[$name] = ($seen[$name] ?? 0) + 1;
            $out[] = $seen[$name] > 1 ? "{$name} ({$seen[$name]})" : $name;
        }

        return $out;
    }

    /**
     * @param  list<string>  $header
     * @param  list<string>  $row
     * @return array<string, string>
     */
    private static function keyed(array $header, array $row): array
    {
        return array_combine($header, array_slice(array_pad($row, count($header), ''), 0, count($header)));
    }
}

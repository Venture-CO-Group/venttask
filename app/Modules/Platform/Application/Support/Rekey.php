<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Support;

use App\Modules\Platform\Domain\FractionalIndex;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Renumbers the position keys of every list in a table with fresh keys (FractionalIndex::nth),
 * keeping each list's order (ties by id). For migrations — runs as the table owner, so it sees
 * every workspace's rows (RLS is enabled, not forced).
 */
final class Rekey
{
    /**
     * @param  list<string>  $partition  the columns that make one list
     * @param  'parent_id is null'|'parent_id is not null'|'parent is null'|null  $where  which rows (a fixed condition)
     */
    public static function table(Connection $db, string $table, array $partition, ?string $where = null, string $id = 'id', string $column = 'position'): void
    {
        foreach ([$table, $id, $column, ...$partition] as $identifier) {
            if (preg_match('/^[a-z_][a-z0-9_]*$/', $identifier) !== 1) {
                throw new InvalidArgumentException("Invalid identifier: {$identifier}");
            }
        }
        // Fail loudly instead of silently renumbering nothing: with row security on, a role that
        // RLS would filter gets an error here (only the table owner may run this).
        $db->statement('set row_security = off');
        $over = implode(', ', $partition);
        $last = null;
        $index = 0;
        $filter = $where === null ? '' : "where {$where}";
        $rows = $db->cursor("select {$id} as id, concat_ws('|', {$over}) as list from {$table} {$filter} order by {$over}, {$column} collate \"C\", {$id}");
        foreach ($rows as $row) {
            $index = $row->list === $last ? $index + 1 : 0;
            $last = $row->list;
            $db->table($table)->where($id, $row->id)->update([$column => FractionalIndex::nth($index)]);
        }
        $db->statement('set row_security = on');
    }
}

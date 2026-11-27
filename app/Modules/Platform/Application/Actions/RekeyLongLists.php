<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Actions;

use App\Modules\Platform\Domain\FractionalIndex;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * ADR-0004: fractional position keys grow when things are inserted at the same spot again and
 * again. This renumbers — in the same order — only the lists whose longest key passed the
 * threshold, one list per transaction, under the same advisory lock the writers of that list
 * take, so a move in flight waits and then lands in the renumbered list. Order ties break by id,
 * exactly as every reader orders.
 */
final class RekeyLongLists
{
    public const THRESHOLD = 200;

    /**
     * @param  ConnectionInterface  $owner  the table owner's connection (sees every workspace)
     * @param  array{table: string, partition: list<string>, where?: string|null, id?: string, lock?: string|null}  $list
     *                                                                                                                     lock: e.g. "venttask:list:project:{project_id}" — the writers' lock name, filled from the list's columns
     * @param  bool  $allWorkspaces  false: run inside a workspace scope, leaving row security on
     * @return list<array<string, string|null>> the partition values of every list that was renumbered
     */
    public function handle(ConnectionInterface $owner, array $list, int $threshold = self::THRESHOLD, bool $allWorkspaces = true): array
    {
        $table = $list['table'];
        $partition = $list['partition'];
        $id = $list['id'] ?? 'id';
        $where = $list['where'] ?? null;
        foreach ([$table, $id, ...$partition] as $identifier) {
            if (preg_match('/^[a-z_][a-z0-9_]*$/', $identifier) !== 1) {
                throw new InvalidArgumentException("Invalid identifier: {$identifier}");
            }
        }
        if ($where !== null && ! in_array($where, ['parent_id is null', 'parent_id is not null'], true)) {
            throw new InvalidArgumentException('Unsupported list condition.');
        }
        $columns = implode(', ', $partition);
        $filter = $where === null ? '' : "and {$where}";

        // As the table owner the command sees every workspace; with row security off a role that RLS
        // would filter gets an error instead of silently renumbering half a list. Inside one
        // workspace's scope ($allWorkspaces = false) the policies stay on and decide.
        if ($allWorkspaces) {
            $owner->statement('set row_security = off');
        }
        try {
            $long = $owner->select("select {$columns} from {$table} where true {$filter} group by {$columns} having max(length(position)) > ?", [$threshold]);
            $done = [];
            foreach ($long as $row) {
                $values = array_map(fn (string $column): ?string => $row->{$column} === null ? null : (string) $row->{$column}, array_combine($partition, $partition));
                $owner->transaction(function () use ($owner, $table, $id, $filter, $values, $list): void {
                    if (($list['lock'] ?? null) !== null) {
                        $name = preg_replace_callback('/\{([a-z_]+)\}/', fn (array $m): string => trim((string) ($values[$m[1]] ?? '')), $list['lock']);
                        $owner->select('select pg_advisory_xact_lock(hashtext(?))', [$name]);
                    }
                    $match = implode(' and ', array_map(fn (string $column): string => $values[$column] === null ? "{$column} is null" : "{$column} = ?", array_keys($values)));
                    $bindings = array_values(array_filter($values, fn (?string $v): bool => $v !== null));
                    $rows = $owner->select("select {$id} as id from {$table} where {$match} {$filter} order by position collate \"C\", {$id} for update", $bindings);
                    foreach ($rows as $index => $item) {
                        $owner->update("update {$table} set position = ? where {$id} = ?", [FractionalIndex::nth($index), $item->id]);
                    }
                });
                $done[] = $values;
            }

            return $done;
        } finally {
            if ($allWorkspaces) {
                $owner->statement('set row_security = on');
            }
        }
    }
}

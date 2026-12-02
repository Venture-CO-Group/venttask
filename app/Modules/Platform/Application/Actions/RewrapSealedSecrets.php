<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Actions;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\SealedColumn;
use App\Modules\Platform\Domain\SealedColumns;
use App\Modules\Platform\Domain\SealRefused;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-0019: moves every sealed secret of every registered column to the active kid. Only the data key
 * is re-wrapped (SecretSealer::rewrap: the ct and the aad binding stay, and the result has fully
 * opened with the row's aad before it is written). One transaction per row with an optimistic
 * `WHERE <column> = <old value>`: a row changed meanwhile is skipped and the next run picks it up; a
 * row that does not open stays on its old kid and is counted. Resumable: a run only touches rows that
 * still need it. Runs as the owner role (every workspace). Logs ids and kids only.
 */
final class RewrapSealedSecrets
{
    public const BATCH = 500;

    private const EMPTY = ['scanned' => 0, 'current' => 0, 'rewrapped' => 0, 'changed' => 0, 'failed' => 0];

    public function __construct(
        private readonly SecretSealer $sealer,
        private readonly SealedColumns $columns,
    ) {}

    /**
     * @param  (Closure(string, array<string, int>): void)|null  $progress  called after every batch with the column's running tally
     * @return array<string, array{scanned: int, current: int, rewrapped: int, changed: int, failed: int}>
     *
     * @throws SealRefused when the key ring is not usable
     */
    public function run(bool $dryRun = false, ?Closure $progress = null): array
    {
        if (! $this->sealer->available()) {
            throw new SealRefused;
        }
        $result = [];
        foreach ($this->columns->all() as $column) {
            $result[$column->name()] = $this->column($column, $dryRun, $progress);
            Log::info('secrets.rewrap_column', ['event' => 'secrets.rewrap_column', 'column' => $column->name(), 'dry_run' => $dryRun, 'to_kid' => $this->sealer->activeKeyId(), ...$result[$column->name()]]);
        }

        return $result;
    }

    /** @return array{scanned: int, current: int, rewrapped: int, changed: int, failed: int} */
    private function column(SealedColumn $column, bool $dryRun, ?Closure $progress): array
    {
        $tally = self::EMPTY;
        $after = '';
        do {
            [$batch, $after] = $this->batch($column, $after, $dryRun);
            foreach ($batch as $key => $count) {
                $tally[$key] += $count;
            }
            if ($progress !== null && $batch['scanned'] > 0) {
                $progress($column->name(), $tally);
            }
        } while ($after !== null);

        return $tally;
    }

    /**
     * One batch of a column: up to BATCH rows with an id after $after. Returns the tally and the id to
     * continue after, or null when the column is done.
     *
     * @return array{0: array{scanned: int, current: int, rewrapped: int, changed: int, failed: int}, 1: ?string}
     */
    private function batch(SealedColumn $column, string $after, bool $dryRun): array
    {
        $owner = DB::connection('pgsql_owner');
        $tally = self::EMPTY;
        $rows = $owner->table($column->table)->select(['id', $column->column, ...$column->columns])
            ->whereNotNull($column->column)->where('id', '>', $after)->orderBy('id')->limit(self::BATCH)->get();
        foreach ($rows as $row) {
            $after = (string) $row->id;
            $tally['scanned']++;
            $tally[$this->row($owner, $column, $row, $dryRun)]++;
        }

        return [$tally, $rows->count() === self::BATCH ? $after : null];
    }

    /** @return 'current'|'rewrapped'|'changed'|'failed' */
    private function row(ConnectionInterface $owner, SealedColumn $column, object $row, bool $dryRun): string
    {
        $old = (string) $row->{$column->column};
        if (! $this->sealer->needsRewrap($old)) {
            return 'current';
        }
        try {
            $new = $this->sealer->rewrap($old, $column->aadFor($row));
        } catch (SealRefused) {
            Log::warning('secrets.rewrap_failed', ['event' => 'secrets.rewrap_failed', 'column' => $column->name(), 'row_id' => (string) $row->id, 'kid' => $this->sealer->keyIdOf($old)]);

            return 'failed';
        }
        if ($dryRun) {
            return 'rewrapped';
        }
        $written = $owner->transaction(fn (): int => $owner->table($column->table)
            ->where('id', $row->id)->where($column->column, $old)->update([$column->column => $new]));

        return $written === 1 ? 'rewrapped' : 'changed';
    }
}

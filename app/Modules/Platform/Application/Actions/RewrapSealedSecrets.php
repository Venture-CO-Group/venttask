<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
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
 * still need it. Runs as the owner role (every workspace). Logs ids and kids only; a real run (not a
 * dry run) leaves one audit row `secrets.rewrapped` (actor "ops": operator, OS user, the active kid,
 * per-column counts and the ids of the rows that failed).
 */
final class RewrapSealedSecrets
{
    public const BATCH = 500;

    public const ACTOR = 'ops';

    /** At most this many failed row ids per column go into the audit row (the log has them all). */
    public const AUDITED_FAILED_IDS = 1000;

    private const EMPTY = ['scanned' => 0, 'current' => 0, 'rewrapped' => 0, 'changed' => 0, 'failed' => 0];

    public function __construct(
        private readonly SecretSealer $sealer,
        private readonly SealedColumns $columns,
        private readonly AuditLog $audit,
        private readonly int $batch = self::BATCH,
    ) {}

    /**
     * @param  (Closure(string, array<string, int>): void)|null  $progress  called after every batch with the column's running counts
     * @param  array{operator?: string, os_user?: string}  $operator  who runs it, for the audit row
     * @return array<string, array{scanned: int, current: int, rewrapped: int, changed: int, failed: int, failed_ids: list<string>}>
     *
     * @throws SealRefused when the sealer is not available
     */
    public function run(bool $dryRun = false, ?Closure $progress = null, array $operator = []): array
    {
        if (! $this->sealer->available()) {
            throw new SealRefused;
        }
        $toKid = $this->sealer->activeKeyId();
        $result = [];
        foreach ($this->columns->all() as $column) {
            $result[$column->name()] = $this->column($column, $dryRun, $progress);
            $counts = array_diff_key($result[$column->name()], ['failed_ids' => true]);
            Log::info('secrets.rewrap_column', ['event' => 'secrets.rewrap_column', 'column' => $column->name(), 'dry_run' => $dryRun, 'to_kid' => $toKid, ...$counts]);
        }
        if (! $dryRun) {
            DB::transaction(fn () => $this->audit->record('secrets.rewrapped', null, 'key_ring', $toKid, null, [
                'to_kid' => $toKid,
                'operator' => $operator['operator'] ?? null,
                'os_user' => $operator['os_user'] ?? null,
                'columns' => array_map(fn (array $tally): array => [...$tally, 'failed_ids' => array_slice($tally['failed_ids'], 0, self::AUDITED_FAILED_IDS)], $result),
            ], self::ACTOR));
        }

        return $result;
    }

    /** @return array{scanned: int, current: int, rewrapped: int, changed: int, failed: int, failed_ids: list<string>} */
    private function column(SealedColumn $column, bool $dryRun, ?Closure $progress): array
    {
        $tally = self::EMPTY;
        $failedIds = [];
        $after = '';
        do {
            [$counts, $failed, $after] = $this->batch($column, $after, $dryRun);
            foreach ($counts as $key => $count) {
                $tally[$key] += $count;
            }
            array_push($failedIds, ...$failed);
            if ($progress !== null && $counts['scanned'] > 0) {
                $progress($column->name(), $tally);
            }
        } while ($after !== null);

        return [...$tally, 'failed_ids' => $failedIds];
    }

    /**
     * One batch of a column: up to $batch rows with an id after $after. Returns the counts, the ids of
     * the rows that failed, and the id to continue after (null when the column is done).
     *
     * @return array{0: array{scanned: int, current: int, rewrapped: int, changed: int, failed: int}, 1: list<string>, 2: ?string}
     */
    private function batch(SealedColumn $column, string $after, bool $dryRun): array
    {
        $owner = DB::connection('pgsql_owner');
        $tally = self::EMPTY;
        $failed = [];
        $rows = $owner->table($column->table)->select(['id', $column->column, ...$column->columns])
            ->whereNotNull($column->column)->where('id', '>', $after)->orderBy('id')->limit($this->batch)->get();
        foreach ($rows as $row) {
            $after = (string) $row->id;
            $tally['scanned']++;
            $outcome = $this->row($owner, $column, $row, $dryRun);
            $tally[$outcome]++;
            if ($outcome === 'failed') {
                $failed[] = $after;
            }
        }

        return [$tally, $failed, $rows->count() === $this->batch ? $after : null];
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

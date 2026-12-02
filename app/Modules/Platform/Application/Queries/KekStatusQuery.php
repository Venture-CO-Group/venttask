<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Queries;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\SealedColumns;
use Illuminate\Support\Facades\DB;

/**
 * ADR-0019: how many sealed secrets each kid holds, per registered column (owner role, every
 * workspace). Envelopes that are not well-formed count under "invalid". Never reads a secret.
 */
final class KekStatusQuery
{
    public const INVALID = '(invalid)'; // not a possible kid (KeyRing::KID_PATTERN)

    public function __construct(
        private readonly SecretSealer $sealer,
        private readonly SealedColumns $columns,
        private readonly int $batch = 1000,
    ) {}

    /** @return array<string, array<string, int>> column => kid => rows */
    public function counts(): array
    {
        $owner = DB::connection('pgsql_owner');
        $result = [];
        foreach ($this->columns->all() as $column) {
            $counts = [];
            $after = '';
            do {
                $rows = $owner->table($column->table)->select(['id', $column->column])
                    ->whereNotNull($column->column)->where('id', '>', $after)->orderBy('id')->limit($this->batch)->get();
                foreach ($rows as $row) {
                    $after = (string) $row->id;
                    $kid = $this->sealer->keyIdOf((string) $row->{$column->column}) ?? self::INVALID;
                    $counts[$kid] = ($counts[$kid] ?? 0) + 1;
                }
            } while ($rows->count() === $this->batch);
            ksort($counts);
            $result[$column->name()] = $counts;
        }

        return $result;
    }
}

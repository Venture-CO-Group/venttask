<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use Closure;

/**
 * ADR-0019: one column that holds SecretSealer envelopes, keyed by a ULID `id`, with the aad its owner
 * seals it with. $columns are the further columns the aad is built from.
 */
final readonly class SealedColumn
{
    /**
     * @param  list<string>  $columns
     * @param  Closure(object): string  $aad
     */
    public function __construct(
        public string $table,
        public string $column,
        public array $columns,
        private Closure $aad,
    ) {}

    public function name(): string
    {
        return "{$this->table}.{$this->column}";
    }

    public function aadFor(object $row): string
    {
        return ($this->aad)($row);
    }
}

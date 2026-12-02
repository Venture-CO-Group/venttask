<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

/**
 * ADR-0019: every column that holds sealed secrets, registered by its owning module's provider, so
 * secrets:rewrap and secrets:kek-status see all of them (the SealedColumnsTest architecture test fails
 * on a *_sealed column that is not registered).
 */
final class SealedColumns
{
    /** @var array<string, SealedColumn> */
    private array $columns = [];

    public function register(SealedColumn $column): void
    {
        $this->columns[$column->name()] = $column;
    }

    /** @return list<SealedColumn> */
    public function all(): array
    {
        return array_values($this->columns);
    }
}

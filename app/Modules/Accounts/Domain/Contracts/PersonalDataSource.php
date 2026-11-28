<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Domain\Contracts;

/**
 * One module's share of a person's data export (spec 18, H33: the right of access). Each module
 * answers for its own tables; the export runs in the person's own scope (RLS: only workspaces they
 * belong to). Implementations are tagged `personal-data`.
 */
interface PersonalDataSource
{
    /** The section name in the export (e.g. "tasks"). */
    public function section(): string;

    /** @return array<int|string, mixed> JSON-ready data about $sub */
    public function for(string $sub): array;
}

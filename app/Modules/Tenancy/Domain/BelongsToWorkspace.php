<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Support\Str;

/**
 * Second line behind RLS (ADR-0002): every Eloquent query on a tenant model is limited to the
 * current WorkspaceContext. No context bound → no rows, never "all rows".
 */
trait BelongsToWorkspace
{
    // Every tenant model is keyed by a ULID: sortable, not guessable (M0.6).
    use HasUlids;

    /** Upper case like every Str::ulid() insert: char(26) comparison is case-sensitive. */
    public function newUniqueId(): string
    {
        return (string) Str::ulid();
    }

    public static function bootBelongsToWorkspace(): void
    {
        static::addGlobalScope('workspace', function (Builder $query): void {
            $context = app()->bound(WorkspaceContext::class) ? app(WorkspaceContext::class) : null;

            if (! $context instanceof WorkspaceContext || $context->workspaceIds === []) {
                $query->whereRaw('0 = 1');

                return;
            }

            $query->whereIn($query->getModel()->qualifyColumn('workspace_id'), $context->workspaceIds);
        });
    }
}

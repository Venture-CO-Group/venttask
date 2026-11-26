<?php

declare(strict_types=1);

namespace App\Modules\Projects\Infrastructure;

use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * ADR-0003: every Project query sees only the projects this user may see, by default — a new
 * endpoint that forgets a check still cannot serve a private project. Trashed rows follow the same
 * rule (SoftDeletes decides whether they are included). Without a scoped context: nothing
 * (the personal, cross-workspace view defines its own rule in M1.4).
 */
final class VisibleProjectsScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app()->bound(WorkspaceContext::class) ? app(WorkspaceContext::class) : null;
        if (! $context instanceof WorkspaceContext || ! $context->isScoped() || $context->role === null) {
            $builder->whereRaw('0 = 1');

            return;
        }

        [$sql, $bindings] = app(ProjectAccess::class)->visibleSql($context, $model->getTable(), liveOnly: false);
        $builder->whereRaw($sql, $bindings);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * ADR-0003: every Task query sees only the tasks this user may see, by default (visibility follows
 * the root task — TaskAccess). A query that already checked a project's visibility may opt out by
 * name (withoutGlobalScope('visible')) and must say why. No scoped context: nothing — the personal,
 * cross-workspace My Day (Queries\MyDay, Actions\OrderMyDay) opts out and applies the same rule
 * per workspace itself.
 */
final class VisibleTasksScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app()->bound(WorkspaceContext::class) ? app(WorkspaceContext::class) : null;
        if (! $context instanceof WorkspaceContext || ! $context->isScoped() || $context->role === null) {
            $builder->whereRaw('0 = 1');

            return;
        }

        [$sql, $bindings] = app(TaskAccess::class)->visibleSql($context, $model->getTable());
        $builder->whereRaw($sql, $bindings);
    }
}

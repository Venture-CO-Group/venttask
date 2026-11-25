<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Horizon dashboard access outside `local`.
     *
     * Locked for everyone until ventSSO login and platform roles land (M0.3).
     * Alerting goes through ventMail later, never through Horizon's own mail notifications.
     */
    protected function gate(): void
    {
        // TODO M0.3: allow ventSSO platform operators (resource_access.venttask.roles contains "operator").
        Gate::define('viewHorizon', static fn (mixed $user = null): bool => false);
    }
}

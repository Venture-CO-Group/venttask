<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Horizon dashboard access outside `local`.
     *
     * Locked for everyone until ventSSO login and platform roles land (M0.3).
     * Alerting goes through ventMail later, never through Horizon's own mail notifications.
     */
    /**
     * Horizon's default lets anyone in when APP_ENV=local. A hosted dev box can run as local, and the
     * dashboard shows job payloads and can retry/delete jobs — so only the gate decides, everywhere.
     */
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(static fn (Request $request): bool => Gate::check('viewHorizon', [$request->user()]));
    }

    protected function gate(): void
    {
        // TODO M0.3: allow ventSSO platform operators (resource_access.venttask.roles contains "operator").
        Gate::define('viewHorizon', static fn (mixed $user = null): bool => false);
    }
}

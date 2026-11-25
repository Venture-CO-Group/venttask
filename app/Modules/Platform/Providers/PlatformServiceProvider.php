<?php

declare(strict_types=1);

namespace App\Modules\Platform\Providers;

use Illuminate\Support\ServiceProvider;

class PlatformServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
    }
}

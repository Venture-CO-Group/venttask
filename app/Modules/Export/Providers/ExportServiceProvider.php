<?php

declare(strict_types=1);

namespace App\Modules\Export\Providers;

use App\Modules\Export\Console\ExpireExportsCommand;
use Illuminate\Support\ServiceProvider;

class ExportServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([ExpireExportsCommand::class]);
        }
    }
}

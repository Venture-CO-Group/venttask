<?php

declare(strict_types=1);

namespace App\Modules\Fields\Providers;

use App\Modules\Fields\Domain\Contracts\FieldImports;
use App\Modules\Fields\Infrastructure\DatabaseFieldImports;
use Illuminate\Support\ServiceProvider;

class FieldsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(FieldImports::class, DatabaseFieldImports::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
    }
}

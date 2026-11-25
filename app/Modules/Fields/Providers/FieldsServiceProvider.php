<?php

declare(strict_types=1);

namespace App\Modules\Fields\Providers;

use Illuminate\Support\ServiceProvider;

class FieldsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }
}

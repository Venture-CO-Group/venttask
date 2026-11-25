<?php

declare(strict_types=1);

namespace App\Modules\Billing\Providers;

use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Billing\Infrastructure\NullBilling;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Billing::class, function (): Billing {
            return match (config('venttask.drivers.billing')) {
                'null' => new NullBilling,
                default => throw new RuntimeException('Unknown billing driver: '.config('venttask.drivers.billing')),
            };
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }
}

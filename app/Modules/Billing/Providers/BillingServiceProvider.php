<?php

declare(strict_types=1);

namespace App\Modules\Billing\Providers;

use App\Modules\Billing\Application\Actions\QueueSeatSync;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Billing\Domain\Contracts\VentPayClient;
use App\Modules\Billing\Infrastructure\HttpVentPayClient;
use App\Modules\Billing\Infrastructure\NullBilling;
use App\Modules\Billing\Infrastructure\VentPayBilling;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\Events\MemberRoleChanged;
use App\Modules\Tenancy\Domain\Events\MembershipChanged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // M5.1: ventPay only with VENTPAY_LIVE=true (a human decision, HUMAN-QUEUE H6); Null otherwise.
        $this->app->singleton(Billing::class, function (): Billing {
            return match (config('venttask.drivers.billing')) {
                'null' => new NullBilling,
                'ventpay' => $this->app->make(VentPayBilling::class),
                default => throw new RuntimeException('Unknown billing driver: '.config('venttask.drivers.billing')),
            };
        });
        $this->app->bind(VentPayClient::class, HttpVentPayClient::class);
    }

    public function boot(): void
    {
        // ventPay 1.33.0: the billable seats follow the membership (a queued, debounced PATCH; Null driver: nothing).
        Event::listen(MemberJoined::class, [QueueSeatSync::class, 'joined']);
        Event::listen(MemberLeft::class, [QueueSeatSync::class, 'left']);
        Event::listen(MemberRoleChanged::class, [QueueSeatSync::class, 'roleChanged']);
        Event::listen(MembershipChanged::class, [QueueSeatSync::class, 'changed']);
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
    }
}

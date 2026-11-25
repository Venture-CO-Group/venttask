<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Providers;

use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Notifications\Infrastructure\NullMailer;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class NotificationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Mailer::class, function (): Mailer {
            return match (config('venttask.drivers.mailer')) {
                'null' => new NullMailer,
                default => throw new RuntimeException('Unknown mailer driver: '.config('venttask.drivers.mailer')),
            };
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }
}

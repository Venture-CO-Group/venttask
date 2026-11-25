<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Providers;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Infrastructure\FakeIdentityDirectory;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AccountsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(IdentityDirectory::class, function (): IdentityDirectory {
            return match (config('venttask.drivers.identity')) {
                'fake' => new FakeIdentityDirectory,
                default => throw new RuntimeException('Unknown identity driver: '.config('venttask.drivers.identity')),
            };
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }
}

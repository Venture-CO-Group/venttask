<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class ModulesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerOwnerConnection();

        /** @var list<class-string<ServiceProvider>> $providers */
        $providers = config('venttask.modules', []);

        foreach ($providers as $provider) {
            $this->app->register($provider);
        }
    }

    private function registerOwnerConnection(): void
    {
        /** @var array<string, mixed> $base */
        $base = config('database.connections.pgsql', []);

        config(['database.connections.pgsql_owner' => array_merge($base, [
            'username' => config('venttask.database.owner_username'),
            'password' => config('venttask.database.owner_password'),
        ])]);
    }
}

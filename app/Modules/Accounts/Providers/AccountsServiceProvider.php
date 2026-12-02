<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Providers;

use App\Modules\Accounts\Application\Listeners\RememberLastWorkspace;
use App\Modules\Accounts\Application\Queries\ProfileData;
use App\Modules\Accounts\Console\ErasePendingAccountsCommand;
use App\Modules\Accounts\Console\ReconcileAccountsCommand;
use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Domain\Contracts\SsoAccountCheck;
use App\Modules\Accounts\Infrastructure\FakeIdentityDirectory;
use App\Modules\Accounts\Infrastructure\NullIdentityDirectory;
use App\Modules\Accounts\Infrastructure\NullSsoAccountCheck;
use App\Modules\Accounts\Infrastructure\VentSsoAccountCheck;
use App\Modules\Accounts\Infrastructure\VentSsoIdentityDirectory;
use App\Modules\Tenancy\Domain\Events\WorkspaceOpened;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use SocialiteProviders\Manager\SocialiteWasCalled;
use Venture\SocialiteVentsso\VentssoExtendSocialite;

class AccountsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // spec 18 (H33): this module's share of the personal data export.
        $this->app->tag([ProfileData::class], 'personal-data');

        $this->app->singleton(IdentityDirectory::class, function ($app): IdentityDirectory {
            return match (config('venttask.drivers.identity')) {
                // The Fake keeps memberships in the cache: a cache flush would lock everyone out.
                'fake' => $app->isProduction()
                    ? throw new RuntimeException('FakeIdentityDirectory must not run in production; switch VENTSSO_ORG_API_LIVE on (HUMAN-QUEUE H2).')
                    : new FakeIdentityDirectory($app['cache']->store()),
                // Only reachable with VENTSSO_ORG_API_LIVE=true, a human decision (HUMAN-QUEUE H2).
                'ventsso' => $app->make(VentSsoIdentityDirectory::class),
                // No ventSSO at all: nothing is written, every profile field is read-only.
                'null' => new NullIdentityDirectory,
                default => throw new RuntimeException('Unknown identity driver: '.config('venttask.drivers.identity')),
            };
        });

        // M6.13 (H19): the nightly reconcile's question to ventSSO — Null until a human sets
        // VENTSSO_RECONCILE_LIVE (and admin:users:exists is on the key — owner decision 2026-12-02).
        $this->app->singleton(SsoAccountCheck::class, fn ($app): SsoAccountCheck => config('venttask.live_flags.ventsso_reconcile')
            ? $app->make(VentSsoAccountCheck::class)
            : new NullSsoAccountCheck);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }

        Event::listen(SocialiteWasCalled::class, VentssoExtendSocialite::class);

        if ($this->app->runningInConsole()) {
            $this->commands([ErasePendingAccountsCommand::class, ReconcileAccountsCommand::class]);
        }
        Event::listen(WorkspaceOpened::class, RememberLastWorkspace::class);
    }
}

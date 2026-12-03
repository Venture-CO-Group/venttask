<?php

declare(strict_types=1);

namespace App\Modules\Api\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Api\Application\Actions\EndApiTokensWithAccess;
use App\Modules\Api\Console\PruneApiTokensCommand;
use App\Modules\Api\Http\Middleware\AllowApiToken;
use App\Modules\Api\Http\Middleware\StartSessionUnlessApiKey;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\Events\MemberRoleChanged;
use App\Modules\Tenancy\Domain\Events\WorkspaceDeleted;
use Illuminate\Auth\RequestGuard;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * M7.6 (ADR-0020): personal API keys. The `api_token` guard holds the key's owner for one request —
 * set only by AuthenticateApiToken after every check (it never resolves a user by itself). The
 * `api.token` alias marks the routes a key may call (modules mark their own in Routes/api.php).
 */
class ApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->register(WebhooksServiceProvider::class); // M7.7 (ADR-0021): outgoing webhooks
        // Built like the framework's own StartSession (SessionServiceProvider), so session blocking
        // (->block()) keeps its cache store (security review, minor).
        $this->app->singleton(StartSessionUnlessApiKey::class, fn (Application $app): StartSessionUnlessApiKey => new StartSessionUnlessApiKey(
            $app->make(SessionManager::class),
            fn (): CacheFactory => $app->make(CacheFactory::class),
        ));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }

        Auth::extend('api_token', function (Application $app, string $name, array $config): RequestGuard {
            $provider = Auth::createUserProvider(is_string($config['provider'] ?? null) ? $config['provider'] : null);

            return new RequestGuard(fn () => null, $app['request'], $provider);
        });
        $this->app['router']->aliasMiddleware('api.token', AllowApiToken::class);

        Event::listen(MemberLeft::class, [EndApiTokensWithAccess::class, 'left']);
        Event::listen(MemberRoleChanged::class, [EndApiTokensWithAccess::class, 'roleChanged']);
        Event::listen(WorkspaceDeleted::class, [EndApiTokensWithAccess::class, 'deleted']);
        Event::listen(AccountErased::class, [EndApiTokensWithAccess::class, 'erased']); // spec 18

        if ($this->app->runningInConsole()) {
            $this->commands([PruneApiTokensCommand::class]);
        }
    }
}

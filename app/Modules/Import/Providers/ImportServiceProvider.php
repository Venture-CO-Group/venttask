<?php

declare(strict_types=1);

namespace App\Modules\Import\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Import\Application\Actions\AssignOnJoin;
use App\Modules\Import\Application\Actions\ForgetErasedHandOvers;
use App\Modules\Import\Console\ForgetImportTokensCommand;
use App\Modules\Import\Console\PruneImportsCommand;
use App\Modules\Import\Domain\Contracts\AsanaApi;
use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Infrastructure\CryptoCoreTokenSealer;
use App\Modules\Import\Infrastructure\HttpAsanaApi;
use App\Modules\Import\Infrastructure\NullTokenSealer;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Venture\Crypto\VentureCrypto;

class ImportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AsanaApi::class, fn ($app): AsanaApi => new HttpAsanaApi(
            $app->make(Factory::class),
            (string) config('venttask.asana.api_base_url'),
            array_map('strtolower', (array) config('venttask.asana.allowed_download_hosts')),
            static function (int $seconds): void {
                sleep($seconds);
            },
        ));
        // ADR-0010: the token is sealed with @venture/crypto-core; without the library or a KEK the
        // sealer says it is not available and the API import is not offered (never own crypto).
        $this->app->singleton(TokenSealer::class, fn ($app): TokenSealer => class_exists(VentureCrypto::class) ? new CryptoCoreTokenSealer($app->make(SecretSealer::class)) : new NullTokenSealer);
    }

    public function boot(): void
    {
        Event::listen(AccountErased::class, [ForgetErasedHandOvers::class, 'handle']); // spec 18 (H33)
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        Event::listen(MemberJoined::class, AssignOnJoin::class);
        if ($this->app->runningInConsole()) {
            $this->commands([ForgetImportTokensCommand::class, PruneImportsCommand::class]);
        }

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
    }
}

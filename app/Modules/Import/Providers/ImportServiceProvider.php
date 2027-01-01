<?php

declare(strict_types=1);

namespace App\Modules\Import\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Import\Application\Actions\AsanaConnection;
use App\Modules\Import\Application\Actions\AssignOnJoin;
use App\Modules\Import\Application\Actions\ForgetErasedHandOvers;
use App\Modules\Import\Console\ForgetImportTokensCommand;
use App\Modules\Import\Console\PruneImportsCommand;
use App\Modules\Import\Domain\Contracts\AsanaApi;
use App\Modules\Import\Domain\Contracts\MondayApi;
use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Infrastructure\CryptoCoreTokenSealer;
use App\Modules\Import\Infrastructure\HttpAsanaApi;
use App\Modules\Import\Infrastructure\HttpMondayApi;
use App\Modules\Import\Infrastructure\NullMondayApi;
use App\Modules\Import\Infrastructure\NullTokenSealer;
use App\Modules\Import\Infrastructure\ServiceWait;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\SealedColumn;
use App\Modules\Platform\Domain\SealedColumns;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Venture\Crypto\VentureCrypto;

class ImportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ADR-0019: the Asana token is a sealed column of the KEK rotation.
        $this->app->resolving(SealedColumns::class, fn (SealedColumns $columns) => $columns->register(new SealedColumn(
            'import_runs', 'token_sealed', ['workspace_id'],
            fn (object $row): string => AsanaConnection::aadFor((string) $row->workspace_id, (string) $row->id),
        )));
        $this->app->bind(AsanaApi::class, fn ($app): AsanaApi => new HttpAsanaApi(
            $app->make(Factory::class),
            (string) config('venttask.asana.api_base_url'),
            array_map('strtolower', (array) config('venttask.asana.allowed_download_hosts')),
            ServiceWait::in($app->runningInConsole()),
            ServiceWait::timeout($app->runningInConsole()),
        ));
        // ADR-0028: nothing goes to monday.com until the owner switches it on (HUMAN-QUEUE H90).
        $this->app->bind(MondayApi::class, fn ($app): MondayApi => config('venttask.drivers.monday_api') === 'http' ? new HttpMondayApi(
            $app->make(Factory::class),
            (string) config('venttask.monday.api_url'),
            (string) config('venttask.monday.api_version'),
            array_map('strtolower', (array) config('venttask.monday.allowed_download_hosts')),
            ServiceWait::in($app->runningInConsole()),
            ServiceWait::timeout($app->runningInConsole()),
        ) : new NullMondayApi);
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

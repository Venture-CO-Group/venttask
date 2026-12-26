<?php

declare(strict_types=1);

namespace App\Modules\Platform\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Platform\Application\Actions\ForgetErasedKeys;
use App\Modules\Platform\Application\Jobs\DrainOutboxSoon;
use App\Modules\Platform\Console\DrainOutboxCommand;
use App\Modules\Platform\Console\PruneCommand;
use App\Modules\Platform\Console\RekeyPositionsCommand;
use App\Modules\Platform\Console\SecretsKekStatusCommand;
use App\Modules\Platform\Console\SecretsRewrapCommand;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\DependencyProbe;
use App\Modules\Platform\Domain\Contracts\EventSubscriptions;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\ServiceTokens;
use App\Modules\Platform\Domain\Contracts\Signatures;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Events\OutboxRecorded;
use App\Modules\Platform\Domain\RequestId;
use App\Modules\Platform\Domain\SealedColumns;
use App\Modules\Platform\Http\Middleware\Idempotent;
use App\Modules\Platform\Http\Middleware\RequireServiceToken;
use App\Modules\Platform\Infrastructure\CryptoCoreSecretSealer;
use App\Modules\Platform\Infrastructure\CryptoCoreSignatures;
use App\Modules\Platform\Infrastructure\DatabaseAuditLog;
use App\Modules\Platform\Infrastructure\DatabaseOutbox;
use App\Modules\Platform\Infrastructure\DatabaseProcessedEvents;
use App\Modules\Platform\Infrastructure\DatabaseUndoTokens;
use App\Modules\Platform\Infrastructure\Health\LiveDependencyProbe;
use App\Modules\Platform\Infrastructure\JwksServiceTokens;
use App\Modules\Platform\Infrastructure\NullServiceTokens;
use App\Modules\Platform\Infrastructure\OutboxEventSubscriptions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // spec 17 internal API: ventSSO service tokens of other Venture services (Null until ventHub, H36).
        $this->app->singleton(ServiceTokens::class, fn ($app): ServiceTokens => config('venttask.internal_api.verifier') === 'jwks' ? $app->make(JwksServiceTokens::class) : new NullServiceTokens);
        // Signature checks through @venture/crypto-core (ADR-0015 superseded: no raw libsodium).
        $this->app->singleton(Signatures::class, fn (): Signatures => CryptoCoreSignatures::fromConfig());
        // ADR-0010: stored secrets (the Asana token, M6.8 the Google refresh token) under VENTTASK_TOKEN_KEK.
        $this->app->singleton(SecretSealer::class, fn (): SecretSealer => CryptoCoreSecretSealer::fromConfig());
        // ADR-0019: the owning modules register their sealed columns (resolving callbacks) for the KEK rotation.
        $this->app->singleton(SealedColumns::class);
        $this->app->scoped(RequestId::class);
        $this->app->bind(AuditLog::class, DatabaseAuditLog::class);
        $this->app->bind(DependencyProbe::class, LiveDependencyProbe::class);
        $this->app->bind(Outbox::class, DatabaseOutbox::class);
        $this->app->bind(ProcessedEvents::class, DatabaseProcessedEvents::class);
        $this->app->bind(UndoTokens::class, DatabaseUndoTokens::class);
        // ADR-0021: durable outbox subscribers (webhooks, M7.8 automations) — once per event, never an import's.
        $this->app->singleton(EventSubscriptions::class, OutboxEventSubscriptions::class);
    }

    public function boot(): void
    {
        // spec 18 (H33): an account erased in ventSSO.
        Event::listen(AccountErased::class, [ForgetErasedKeys::class, 'handle']);
        // A committed domain event is delivered within seconds (DrainOutboxSoon), not a minute.
        if (config('venttask.outbox.drain_on_commit')) {
            Event::listen(OutboxRecorded::class, fn () => DrainOutboxSoon::dispatch());
        }
        $this->app['router']->aliasMiddleware('idempotent', Idempotent::class);
        $this->app['router']->aliasMiddleware('service.token', RequireServiceToken::class);

        if ($this->app->runningInConsole()) {
            $this->commands([DrainOutboxCommand::class, PruneCommand::class, RekeyPositionsCommand::class, SecretsKekStatusCommand::class, SecretsRewrapCommand::class]);
        }

        self::assertSafeTrustedProxies(config('trustedproxy.proxies'));

        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
    }

    /**
     * Allowlist: every entry must be a concrete IP or a CIDR narrower than /0. Wildcards, /0
     * ranges and Laravel's REMOTE_ADDR / PRIVATE_SUBNETS keywords all mean "believe
     * X-Forwarded-For from any caller", which defeats the throttle and spoofs client IPs.
     */
    public static function assertSafeTrustedProxies(mixed $proxies): void
    {
        $entries = is_string($proxies) ? explode(',', $proxies) : (is_array($proxies) ? $proxies : []);

        foreach ($entries as $entry) {
            $entry = is_string($entry) ? trim($entry) : '';

            if ($entry === '' && is_string($proxies) && trim($proxies) === '') {
                continue;
            }

            if (! self::isNarrowIpOrCidr($entry)) {
                throw new RuntimeException('TRUSTED_PROXIES accepts only IPs or CIDRs narrower than /0; leave it empty behind Caddy.');
            }
        }
    }

    private static function isNarrowIpOrCidr(string $entry): bool
    {
        [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if ($prefix === null) {
            return true;
        }

        $max = str_contains((string) $ip, ':') ? 128 : 32;

        return ctype_digit($prefix) && (int) $prefix >= 1 && (int) $prefix <= $max;
    }
}

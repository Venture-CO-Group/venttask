<?php

declare(strict_types=1);

namespace App\Modules\Api\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Api\Application\Actions\EndWebhooksOfCreator;
use App\Modules\Api\Application\Actions\EnqueueWebhooks;
use App\Modules\Api\Console\DispatchWebhooksCommand;
use App\Modules\Api\Console\PruneWebhooksCommand;
use App\Modules\Api\Domain\Contracts\DnsResolver;
use App\Modules\Api\Domain\Contracts\WebhookTransport;
use App\Modules\Api\Domain\WebhookSecret;
use App\Modules\Api\Infrastructure\CurlWebhookTransport;
use App\Modules\Api\Infrastructure\NullWebhookTransport;
use App\Modules\Api\Infrastructure\SystemDnsResolver;
use App\Modules\Platform\Domain\Contracts\EventSubscriptions;
use App\Modules\Platform\Domain\SealedColumn;
use App\Modules\Platform\Domain\SealedColumns;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * M7.7 (ADR-0021): outgoing webhooks — the endpoints, the outbox subscription, delivery on the
 * `webhooks` queue, the egress driver (curl only with WEBHOOKS_LIVE; Null until the server's outgoing
 * HTTPS is opened — HUMAN-QUEUE) and the sealed signing secrets (KEK rotation, ADR-0019).
 */
final class WebhooksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ADR-0019: both secret columns are part of the KEK rotation (same aad: the endpoint row).
        $this->app->resolving(SealedColumns::class, function (SealedColumns $columns): void {
            foreach (['secret_sealed', 'previous_secret_sealed'] as $column) {
                $columns->register(new SealedColumn(
                    'webhook_endpoints', $column, ['workspace_id'],
                    fn (object $row): string => WebhookSecret::aad(trim((string) $row->workspace_id), (string) $row->id),
                ));
            }
        });
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
        $this->app->singleton(WebhookTransport::class, fn (): WebhookTransport => config('venttask.drivers.webhooks') === 'curl'
            ? new CurlWebhookTransport
            : new NullWebhookTransport);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/webhooks.php');
        }

        $this->app->make(EnqueueWebhooks::class)->subscribe($this->app->make(EventSubscriptions::class));
        Event::listen(MemberJoined::class, [EnqueueWebhooks::class, 'memberJoined']);
        Event::listen(MemberLeft::class, [EndWebhooksOfCreator::class, 'left']);
        Event::listen(AccountErased::class, [EndWebhooksOfCreator::class, 'erased']); // spec 18

        if ($this->app->runningInConsole()) {
            $this->commands([DispatchWebhooksCommand::class, PruneWebhooksCommand::class]);
        }
    }
}

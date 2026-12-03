<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Api\Domain\Events\WebhookEndpointDisabled;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.7 (ADR-0021, Figma 174:27484): a webhook endpoint was switched off — its creator hears about 3
 * days of failures, the other admins about a creator who lost the role or the account. The line opens
 * Settings · Webhooks; it names the endpoint by host and path only.
 */
final class NotifyOnWebhookDisabled
{
    public const ACTOR = 'system:webhooks';

    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly WorkspaceScope $scope,
        private readonly Notify $notify,
    ) {}

    public function handle(WebhookEndpointDisabled $event): void
    {
        $this->processed->once('notifications', $event->eventId, function () use ($event): void {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner'), function () use ($event): void {
                $kind = $event->reason === 'failing' ? 'webhook_failing' : 'webhook_orphaned';
                $this->notify->people($event->eventId, $event->workspaceId, $kind, null, self::ACTOR, $event->recipients, [], [
                    'endpoint' => $event->label, 'endpoint_id' => $event->endpointId, 'reason' => $event->reason,
                ]);
            });
        });
    }
}

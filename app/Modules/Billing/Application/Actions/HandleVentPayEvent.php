<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Actions;

use App\Modules\Billing\Application\Jobs\RefreshEntitlementsJob;
use App\Modules\Billing\Domain\CustomerRef;
use App\Modules\Billing\Domain\WebhookEventKey;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use Illuminate\Support\Facades\Log;

/**
 * A verified ventPay event (ventPay docs/webhook-consumers.md 3.0.3): only a trigger. Once per event
 * id, an `entitlement.changed` / `subscription.changed` / `subscription.canceled` about one of OUR
 * customer references queues a read-back from ventPay; nothing in the payload is ever stored or
 * believed — a subscription id it names is asked about, and kept only if ventPay says it is ours.
 * Other types, other apps' references, `[forgotten]`, null or a missing reference are acknowledged
 * and ignored (a missing one is logged: it can only be a delivery from before ventPay sent it).
 */
final class HandleVentPayEvent
{
    public const TRIGGERS = ['entitlement.changed', 'subscription.changed', 'subscription.canceled'];

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(private readonly ProcessedEvents $processed) {}

    /** @param  array<mixed>  $payload */
    public function handle(string $eventId, string $type, array $payload): void
    {
        if (! in_array($type, self::TRIGGERS, true)) {
            return;
        }
        if (! array_key_exists('customer_ref', $payload)) {
            Log::warning('ventpay.webhook_customer_ref_missing', ['event' => 'ventpay.webhook_customer_ref_missing', 'type' => $type]);

            return;
        }
        $workspaceId = CustomerRef::workspaceId($payload['customer_ref']);
        if ($workspaceId === null) {
            return;
        }
        $hint = str_starts_with($type, 'subscription.') && is_string($payload['subscription_id'] ?? null) && preg_match(self::UUID, $payload['subscription_id']) === 1
            ? strtolower($payload['subscription_id'])
            : null;

        $this->processed->once('ventpay-webhook', WebhookEventKey::of($eventId), function () use ($workspaceId, $hint): void {
            RefreshEntitlementsJob::dispatch($workspaceId, $hint)->afterCommit();
        });
    }
}

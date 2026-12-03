<?php

declare(strict_types=1);

namespace App\Modules\Api\Infrastructure;

use App\Modules\Api\Domain\Contracts\WebhookTransport;
use App\Modules\Api\Domain\PinnedRequest;
use App\Modules\Api\Domain\TransportResult;

/**
 * WEBHOOKS_LIVE=false: nothing leaves the server (its outgoing HTTPS is not opened yet — HUMAN-QUEUE).
 * Deliveries wait queued (no attempt is counted); the test ping answers "egress_off".
 */
final class NullWebhookTransport implements WebhookTransport
{
    public function available(): bool
    {
        return false;
    }

    public function post(PinnedRequest $request): TransportResult
    {
        return TransportResult::failed('egress_off');
    }
}

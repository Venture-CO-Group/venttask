<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain\Contracts;

use App\Modules\Api\Domain\PinnedRequest;
use App\Modules\Api\Domain\TransportResult;

/**
 * Sends one webhook POST to an address already checked (ADR-0021): connects to $request->ip only, with
 * TLS checked against the host name, no redirects, the timeout and the read limit of the request. The
 * live driver (curl) runs only with WEBHOOKS_LIVE (the server's egress must be opened first — HUMAN-QUEUE);
 * the Null driver sends nothing.
 */
interface WebhookTransport
{
    public function available(): bool;

    public function post(PinnedRequest $request): TransportResult;
}

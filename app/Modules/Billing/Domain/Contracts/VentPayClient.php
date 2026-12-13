<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use App\Modules\Billing\Domain\EntitlementsFetch;
use App\Modules\Billing\Domain\VentPayRefused;
use App\Modules\Billing\Domain\VentPayUnavailable;

/**
 * ventPay's /v1 API as ventTask uses it (ventPay docs/openapi/ventpay-v1.yaml). Every state-changing
 * call carries an Idempotency-Key. Card data never passes through here: the checkout and the card
 * page are ventPay's (its gateway's) hosted pages.
 *
 * @throws VentPayUnavailable not configured, no token, network or 5xx
 * @throws VentPayRefused a 4xx other than the ones a method turns into a value
 */
interface VentPayClient
{
    /** GET /v1/entitlements?customer_ref=…, If-None-Match with the stored ETag (304 and 404 are values). */
    public function entitlements(string $customerRef, ?string $etag): EntitlementsFetch;

    /**
     * GET /v1/subscriptions/{id}; null for a 404 (not ours, or no such subscription).
     *
     * `quantity` (the seat count, ventPay 1.33.0) is null when ventPay does not say.
     *
     * @return array{id: string, customer_ref: string|null, plan_version_id: string, state: string, cancel_at_period_end: bool, quantity: int|null}|null
     */
    public function subscription(string $subscriptionId): ?array;

    /**
     * PATCH /v1/subscriptions/{id} `{quantity}` (ventPay 1.33.0): the seat count on the same plan version,
     * prorated. Returns the quantity ventPay recorded, null when its answer carries none. A 4xx is a VentPayRefused whose `problem` is the
     * RFC 7807 slug (quantity-unchanged, quantity-not-applicable, quantity-above-price-tiers, 409s …).
     */
    public function changeQuantity(string $subscriptionId, int $quantity, string $idempotencyKey): ?int;

    /**
     * POST /v1/checkout-sessions. `url` is ventPay's own `hosted_url` (the /r/ link), the provider's
     * deprecated `url` only when ventPay sent no `hosted_url`; https only.
     *
     * @param  array<string, mixed>  $body
     * @return array{url: string|null, subscription_id: string, subscription_state: string}
     */
    public function checkout(array $body, string $idempotencyKey): array;

    /** POST /v1/billing-portal-sessions: the hosted page's address (`hosted_url`, else the deprecated `url`; https only). */
    public function portal(string $customerRef, string $returnUrl, string $idempotencyKey): string;
}

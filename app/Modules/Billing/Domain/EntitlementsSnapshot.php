<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

use DateTimeImmutable;

/**
 * What `GET /v1/entitlements` answered (ventPay OpenAPI getEntitlements): a snapshot, not a decision.
 * A feature value of null is UNLIMITED, 0 is "not in the plan" — never the same thing.
 */
final readonly class EntitlementsSnapshot
{
    /**
     * @param  array<string, int|null>  $features
     * @param  'full'|'read_only'|'revoked'  $access
     */
    public function __construct(
        public ?string $plan,
        public string $status,
        public array $features,
        public string $access,
        public ?DateTimeImmutable $validUntil,
        public string $etag,
        public bool $cancelAtPeriodEnd,
    ) {}
}

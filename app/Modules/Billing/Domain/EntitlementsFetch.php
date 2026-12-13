<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

/** The outcome of one entitlements read-back: a new snapshot, "still the same" (304) or "no such customer" (404). */
final readonly class EntitlementsFetch
{
    private function __construct(public string $outcome, public ?EntitlementsSnapshot $snapshot = null) {}

    public static function fresh(EntitlementsSnapshot $snapshot): self
    {
        return new self('fresh', $snapshot);
    }

    public static function notModified(): self
    {
        return new self('not_modified');
    }

    public static function notFound(): self
    {
        return new self('not_found');
    }
}

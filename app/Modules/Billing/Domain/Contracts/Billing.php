<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use App\Modules\Billing\Domain\Entitlements;

interface Billing
{
    public function entitlementsFor(string $workspaceId): Entitlements;

    public function changeSeatQuantity(string $workspaceId, int $seats, string $idempotencyKey): void;
}

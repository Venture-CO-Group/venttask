<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Billing\Domain\Entitlements;
use Illuminate\Support\Facades\Log;

class NullBilling implements Billing
{
    public function entitlementsFor(string $workspaceId): Entitlements
    {
        /** @var array<string, int|bool> $defaults */
        $defaults = config('venttask.default_entitlements', []);

        return new Entitlements($defaults);
    }

    public function changeSeatQuantity(string $workspaceId, int $seats, string $idempotencyKey): void
    {
        Log::info('billing.null_driver', [
            'event' => 'billing.seat_change_skipped',
            'workspace_id' => $workspaceId,
            'seats' => $seats,
            'todo' => 'VENTPAY_LIVE=false — HUMAN-QUEUE H6',
        ]);
    }
}

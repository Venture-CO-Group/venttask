<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Queries;

use App\Modules\Billing\Application\Actions\ManageSubscription;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * Settings · Billing for the owner: the plan as ventPay last said it, how fresh that is, and what can
 * be chosen. No price: the hosted checkout shows it (the frontend never computes money).
 */
final class BillingOverview
{
    public function __construct(private readonly BillingMirror $mirror) {}

    /** @return array<string, mixed> */
    public function for(WorkspaceContext $context): array
    {
        $connected = ManageSubscription::connected();
        $mirror = $connected ? $this->mirror->find((string) $context->workspaceId) : null;
        $plans = [];
        foreach ((array) config('venttask.ventpay.plans', []) as $key => $version) {
            $plans[] = ['key' => (string) $key, 'available' => $connected && is_string($version) && $version !== ''];
        }

        return [
            'connected' => $connected,
            'plan' => $mirror !== null && BillingMirror::usable($mirror) ? $mirror['plan'] : null,
            'status' => $mirror['status'] ?? null,
            'access' => $mirror['access'] ?? null,
            'valid_until' => ($mirror['valid_until'] ?? null)?->toIso8601String(),
            'cancel_at_period_end' => $mirror['cancel_at_period_end'] ?? false,
            'subscription_state' => $mirror['subscription_state'] ?? null,
            'has_account' => ($mirror['subscription_id'] ?? null) !== null || ($mirror['plan'] ?? null) !== null,
            'synced_at' => ($mirror['synced_at'] ?? null)?->toIso8601String(),
            // ventPay has not answered within the grace period: the Free profile applies meanwhile.
            'stale' => $mirror !== null && $mirror['plan'] !== null && ! BillingMirror::usable($mirror),
            'plans' => $plans,
            'currencies' => array_values((array) config('venttask.ventpay.currencies', [])),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Seats as the plan counts them (spec 5.4, ventPay entitlements): owners, admins and members take a
 * seat; guests are free up to the plan's guest allowance, beyond it each takes one. Pending
 * invitations are shown, never refused.
 */
final class Seats
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Billing $billing,
    ) {}

    /**
     * @param  int|null  $guestAllowance  count the guests against this allowance instead of the workspace's current
     *                                    `guests.max` (a checkout for a plan it is not on yet); null: the current one
     * @return array{used: int, max: int, guests: int, guests_max: int, pending: int, pending_guests: int}
     */
    public function of(WorkspaceContext $context, ?int $guestAllowance = null): array
    {
        $entitlements = $this->billing->entitlementsFor((string) $context->workspaceId);
        $roles = $this->db->table('workspace_members')->where('workspace_id', $context->workspaceId)->groupBy('role')->selectRaw('role, count(*) as n')->pluck('n', 'role');
        $pending = $this->db->table('invitations')->where('workspace_id', $context->workspaceId)->where('status', 'pending')->where('expires_at', '>', now())
            ->groupBy('role')->selectRaw('role, count(*) as n')->pluck('n', 'role');
        $guests = (int) ($roles['guest'] ?? 0);
        $guestsMax = $guestAllowance ?? $entitlements->int('guests.max');

        return [
            'used' => (int) ($roles['owner'] ?? 0) + (int) ($roles['admin'] ?? 0) + (int) ($roles['member'] ?? 0) + max(0, $guests - $guestsMax),
            'max' => $entitlements->int('seats.max'),
            'guests' => $guests,
            'guests_max' => $guestsMax,
            'pending' => (int) ($pending['admin'] ?? 0) + (int) ($pending['member'] ?? 0),
            'pending_guests' => (int) ($pending['guest'] ?? 0),
        ];
    }
}

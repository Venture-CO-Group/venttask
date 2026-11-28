<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;

/**
 * A verified ventSSO webhook delivery (docs/integration/webhooks.md in ventSSO), handled once per
 * delivery id: `user.deleted` erases the account, `organization.member.removed` ends the membership
 * at once (instead of at the next resync). Anything else is acknowledged and ignored.
 */
final class HandleVentSsoEvent
{
    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly EraseAccount $erase,
        private readonly MembershipMirror $memberships,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function handle(string $deliveryId, string $type, array $data): void
    {
        $user = is_scalar($data['user'] ?? null) ? (string) $data['user'] : '';
        if ($user === '' || ! in_array($type, ['user.deleted', 'organization.member.removed', 'organization.member.role_changed'], true)) {
            return;
        }
        $this->processed->once('ventsso-webhook', $deliveryId, function () use ($type, $user): void {
            match ($type) {
                'user.deleted' => $this->erase->handle($user),
                default => $this->memberships->syncFor($user),
            };
        });
    }
}

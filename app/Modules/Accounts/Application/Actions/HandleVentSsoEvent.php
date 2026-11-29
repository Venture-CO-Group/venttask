<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Infrastructure\SsoOrganizations;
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
        private readonly SsoOrganizations $organizations,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function handle(string $deliveryId, string $type, array $data): void
    {
        $user = is_scalar($data['user'] ?? null) ? (string) $data['user'] : '';
        if ($user === '' || ! in_array($type, ['user.deleted', 'organization.member.added', 'organization.member.removed', 'organization.member.role_changed'], true)) {
            return;
        }
        $this->processed->once('ventsso-webhook', $deliveryId, function () use ($type, $user, $data): void {
            if ($type === 'user.deleted') {
                $this->erase->handle($user);

                return;
            }
            // The membership as ventSSO now has it, then the mirror (ventSSO v1.11 has no lookup by person).
            $orgId = is_scalar($data['organization_id'] ?? null) ? (string) $data['organization_id'] : '';
            if ($orgId !== '') {
                $ended = $type === 'organization.member.removed' || in_array($data['status'] ?? 'active', ['removed', 'suspended'], true);
                $this->organizations->apply($user, $orgId, $ended ? null : (is_string($data['role'] ?? null) ? $data['role'] : null), null);
            }
            $this->memberships->syncFor($user);
        });
    }
}

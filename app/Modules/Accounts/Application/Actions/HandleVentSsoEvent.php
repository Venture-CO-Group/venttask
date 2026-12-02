<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Accounts\Infrastructure\SsoOrganizations;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A verified ventSSO webhook delivery (docs/integration/webhooks.md in ventSSO), handled once per
 * delivery id: `user.deleted` erases the account, `organization.member.removed` ends the membership
 * at once (instead of at the next resync), `user.updated` (M6.13, H42) asks ventSSO for the person
 * and refreshes the profile mirror. Anything else is acknowledged and ignored.
 */
final class HandleVentSsoEvent
{
    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly EraseAccount $erase,
        private readonly MembershipMirror $memberships,
        private readonly SsoOrganizations $organizations,
        private readonly IdentityDirectory $directory,
        private readonly MirrorVentSsoProfile $mirror,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function handle(string $deliveryId, string $type, array $data): void
    {
        $user = is_scalar($data['user'] ?? null) ? (string) $data['user'] : '';
        if ($user === '' || ! in_array($type, ['user.deleted', 'user.updated', 'organization.member.added', 'organization.member.removed', 'organization.member.role_changed'], true)) {
            return;
        }
        $this->processed->once('ventsso-webhook', $deliveryId, function () use ($type, $user, $data): void {
            if ($type === 'user.deleted') {
                $this->erase->handle($user);

                return;
            }
            // Security re-review SHOULD-1: after the erasure only user.deleted counts — a late,
            // retried member.added / role_changed / user.updated must not bring anything back.
            if ($this->organizations->erased($user)) {
                Log::info('identity.event_for_erased_ignored', ['event' => 'identity.event_for_erased_ignored', 'type' => $type, 'sub' => $user]);

                return;
            }
            if ($type === 'user.updated') {
                $this->refresh($user);

                return;
            }
            // The membership as ventSSO now has it, then the mirror (ventSSO v1.11 has no lookup by person).
            $orgId = is_scalar($data['organization_id'] ?? null) ? (string) $data['organization_id'] : '';
            if ($orgId !== '') {
                $ended = $type === 'organization.member.removed' || in_array($data['status'] ?? 'active', ['removed', 'suspended'], true);
                $role = is_string($data['role'] ?? null) ? $data['role'] : null;
                // A change without a role (ventSSO sends one when only per-app roles changed) says
                // nothing about the membership: keep what is known (incident 2026-12-02). Only an
                // explicit removal or a removed / suspended status ends it.
                if ($ended || $role !== null) {
                    $this->organizations->apply($user, $orgId, $ended ? null : $role, null);
                }
            }
            $this->memberships->syncFor($user);
        });
    }

    /**
     * Only someone who uses ventTask has a mirror to refresh. ventSSO not answering is logged and
     * acknowledged: the next sign-in mirrors the claims anyway.
     */
    private function refresh(string $sub): void
    {
        $profile = UserProfile::query()->whereNull('erased_at')->find($sub);
        if ($profile === null) {
            return;
        }
        try {
            $user = $this->directory->userProfile($sub);
        } catch (Throwable $e) {
            Log::warning('identity.user_refresh_failed', ['event' => 'identity.user_refresh_failed', 'sub' => $sub, 'error' => $e::class]);

            return;
        }
        if ($user !== null) {
            $this->mirror->apply($profile, $user, complete: false)->save();
        }
    }
}

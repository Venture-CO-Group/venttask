<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Contracts;

use App\Modules\Tenancy\Domain\Membership;

interface MembershipMirror
{
    /** Cache key prefix (+ sub) holding the unix time of the account's last successful sync. */
    public const SYNCED_AT_KEY = 'tenancy:memberships-synced-at:';

    /**
     * Copies the account's ventSSO organisations and roles into workspaces / workspace_members:
     * new organisations become workspaces, changed roles are updated, lost memberships removed.
     *
     * @return list<Membership> the account's memberships after the sync
     */
    public function syncFor(string $sub): array;
}

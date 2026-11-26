<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Contracts;

use App\Modules\Tenancy\Domain\Membership;

interface MembershipMirror
{
    /**
     * Copies the account's ventSSO organisations and roles into workspaces / workspace_members:
     * new organisations become workspaces, changed roles are updated, lost memberships removed.
     *
     * @return list<Membership> the account's memberships after the sync
     */
    public function syncFor(string $sub): array;
}

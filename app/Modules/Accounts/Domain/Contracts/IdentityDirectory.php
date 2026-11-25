<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Domain\Contracts;

interface IdentityDirectory
{
    /**
     * @return list<array{org_id: string, name: string, role: string}>
     */
    public function membershipsFor(string $sub): array;

    public function createOrganization(string $ownerSub, string $name, string $locale): string;

    public function invite(string $orgId, string $email, string $role, string $locale, string $invitedBySub): string;

    public function revokeInvitation(string $orgId, string $invitationId): void;

    public function changeRole(string $orgId, string $sub, string $role): void;

    public function removeMember(string $orgId, string $sub): void;
}

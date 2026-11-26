<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Domain\Contracts;

interface IdentityDirectory
{
    /**
     * @return list<array{org_id: string, name: string, role: string}>
     */
    public function membershipsFor(string $sub): array;

    /**
     * @param  string|null  $idempotencyKey  the same key returns the same organisation (a retry
     *                                       after a failure further on must not create a second)
     */
    public function createOrganization(string $ownerSub, string $name, string $locale, ?string $idempotencyKey = null): string;

    public function invite(string $orgId, string $email, string $role, string $locale, string $invitedBySub): string;

    public function revokeInvitation(string $orgId, string $invitationId): void;

    public function changeRole(string $orgId, string $sub, string $role): void;

    public function removeMember(string $orgId, string $sub): void;
}

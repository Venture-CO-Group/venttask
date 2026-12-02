<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Infrastructure;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Domain\ProfileFieldReadOnly;
use RuntimeException;

/**
 * No ventSSO at all (rule 3: every external call behind an interface, with a Null driver): nobody
 * belongs anywhere, nothing is written, every profile field is read-only. Writes say so loudly
 * instead of pretending to work.
 */
final class NullIdentityDirectory implements IdentityDirectory
{
    public function membershipsFor(string $sub): array
    {
        return [];
    }

    public function createOrganization(string $ownerSub, string $name, string $locale, ?string $idempotencyKey = null): string
    {
        throw new RuntimeException('ventSSO is not connected (NullIdentityDirectory).');
    }

    public function invite(string $orgId, string $email, string $role, string $locale, string $invitedBySub): string
    {
        throw new RuntimeException('ventSSO is not connected (NullIdentityDirectory).');
    }

    public function revokeInvitation(string $orgId, string $invitationId): void {}

    public function acceptInvitation(string $orgId, string $invitationId, string $sub): void
    {
        throw new RuntimeException('ventSSO is not connected (NullIdentityDirectory).');
    }

    public function changeRole(string $orgId, string $sub, string $role): void
    {
        throw new RuntimeException('ventSSO is not connected (NullIdentityDirectory).');
    }

    public function removeMember(string $orgId, string $sub): void
    {
        throw new RuntimeException('ventSSO is not connected (NullIdentityDirectory).');
    }

    public function writableProfileFields(): array
    {
        return [];
    }

    public function updateProfile(string $sub, array $fields, string $idempotencyKey): void
    {
        throw new ProfileFieldReadOnly(array_keys($fields));
    }

    /** No ventSSO: nobody to ask (M6.13). */
    public function userProfile(string $sub): ?array
    {
        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Infrastructure;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use Illuminate\Support\Str;
use InvalidArgumentException;

class FakeIdentityDirectory implements IdentityDirectory
{
    /** @var array<string, string> */
    private array $organizations = [];

    /** @var array<string, array<string, string>> */
    private array $members = [];

    /** @var array<string, array{org_id: string, email: string, role: string, locale: string}> */
    private array $invitations = [];

    public function membershipsFor(string $sub): array
    {
        $result = [];

        foreach ($this->members as $orgId => $members) {
            if (isset($members[$sub])) {
                $result[] = ['org_id' => $orgId, 'name' => $this->organizations[$orgId], 'role' => $members[$sub]];
            }
        }

        return $result;
    }

    public function createOrganization(string $ownerSub, string $name, string $locale): string
    {
        $orgId = (string) Str::ulid();
        $this->organizations[$orgId] = $name;
        $this->members[$orgId] = [$ownerSub => 'owner'];

        return $orgId;
    }

    public function invite(string $orgId, string $email, string $role, string $locale, string $invitedBySub): string
    {
        $this->assertOrganization($orgId);
        $id = (string) Str::ulid();
        $this->invitations[$id] = ['org_id' => $orgId, 'email' => $email, 'role' => $role, 'locale' => $locale];

        return $id;
    }

    public function revokeInvitation(string $orgId, string $invitationId): void
    {
        unset($this->invitations[$invitationId]);
    }

    public function changeRole(string $orgId, string $sub, string $role): void
    {
        $this->assertOrganization($orgId);
        $this->members[$orgId][$sub] = $role;
    }

    public function removeMember(string $orgId, string $sub): void
    {
        $this->assertOrganization($orgId);
        unset($this->members[$orgId][$sub]);
    }

    public function acceptInvitation(string $invitationId, string $sub): void
    {
        $invitation = $this->invitations[$invitationId] ?? throw new InvalidArgumentException('Unknown invitation.');
        $this->members[$invitation['org_id']][$sub] = $invitation['role'];
        unset($this->invitations[$invitationId]);
    }

    private function assertOrganization(string $orgId): void
    {
        if (! isset($this->organizations[$orgId])) {
            throw new InvalidArgumentException('Unknown organization.');
        }
    }
}

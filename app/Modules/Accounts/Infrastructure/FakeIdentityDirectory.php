<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Infrastructure;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Stand-in for the ventSSO organisation API while VENTSSO_ORG_API_LIVE=false. With a cache
 * store it keeps its state between requests, so sign-in, workspace creation and switching
 * work end to end locally; without one it lives for a single test.
 *
 * Local only (refused in production): the state is one cache entry written read-modify-write,
 * so concurrent writes can lose each other, and a cache:clear makes the next sign-in mirror
 * every membership away.
 */
class FakeIdentityDirectory implements IdentityDirectory
{
    private const STATE_KEY = 'fake-identity-directory:v1';

    /** @var array<string, string> */
    private array $organizations = [];

    /** @var array<string, array<string, string>> */
    private array $members = [];

    /** @var array<string, array{org_id: string, email: string, role: string, locale: string}> */
    private array $invitations = [];

    /** @var array<string, string> idempotency key => org id */
    private array $createdByKey = [];

    public function __construct(private readonly ?Repository $store = null)
    {
        /** @var array{organizations?: array<string, string>, members?: array<string, array<string, string>>, invitations?: array<string, array{org_id: string, email: string, role: string, locale: string}>, created_by_key?: array<string, string>}|null $state */
        $state = $this->store?->get(self::STATE_KEY);
        $this->organizations = $state['organizations'] ?? [];
        $this->members = $state['members'] ?? [];
        $this->invitations = $state['invitations'] ?? [];
        $this->createdByKey = $state['created_by_key'] ?? [];
    }

    private function persist(): void
    {
        $this->store?->forever(self::STATE_KEY, [
            'organizations' => $this->organizations,
            'members' => $this->members,
            'invitations' => $this->invitations,
            'created_by_key' => $this->createdByKey,
        ]);
    }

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

    public function createOrganization(string $ownerSub, string $name, string $locale, ?string $idempotencyKey = null): string
    {
        if ($idempotencyKey !== null && isset($this->createdByKey[$idempotencyKey])) {
            return $this->createdByKey[$idempotencyKey];
        }

        $orgId = (string) Str::ulid();
        if ($idempotencyKey !== null) {
            $this->createdByKey[$idempotencyKey] = $orgId;
        }
        $this->organizations[$orgId] = $name;
        $this->members[$orgId] = [$ownerSub => 'owner'];
        $this->persist();

        return $orgId;
    }

    public function invite(string $orgId, string $email, string $role, string $locale, string $invitedBySub): string
    {
        $this->assertOrganization($orgId);
        $id = (string) Str::ulid();
        $this->invitations[$id] = ['org_id' => $orgId, 'email' => $email, 'role' => $role, 'locale' => $locale];
        $this->persist();

        return $id;
    }

    public function revokeInvitation(string $orgId, string $invitationId): void
    {
        unset($this->invitations[$invitationId]);
        $this->persist();
    }

    public function changeRole(string $orgId, string $sub, string $role): void
    {
        $this->assertOrganization($orgId);
        $this->members[$orgId][$sub] = $role;
        $this->persist();
    }

    public function removeMember(string $orgId, string $sub): void
    {
        $this->assertOrganization($orgId);
        unset($this->members[$orgId][$sub]);
        $this->persist();
    }

    public function acceptInvitation(string $orgId, string $invitationId, string $sub): void
    {
        $invitation = $this->invitations[$invitationId] ?? throw new InvalidArgumentException('Unknown invitation.');
        if ($invitation['org_id'] !== $orgId) {
            throw new InvalidArgumentException('Invitation of another organization.');
        }
        $this->members[$invitation['org_id']][$sub] = $invitation['role'];
        unset($this->invitations[$invitationId]);
        $this->persist();
    }

    private function assertOrganization(string $orgId): void
    {
        if (! isset($this->organizations[$orgId])) {
            throw new InvalidArgumentException('Unknown organization.');
        }
    }
}

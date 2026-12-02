<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Infrastructure;

use Illuminate\Support\Facades\DB;

/**
 * The organisations ventSSO says a person belongs to: the `organizations` claim of their last
 * sign-in ([{id, slug, name, roles}]), updated by the organization.member.* webhooks in between.
 * The roles are ventSSO's (owner / admin / member); a guest is a ventTask refinement of member
 * (account_org_guests).
 */
final class SsoOrganizations
{
    private const RANK = ['owner' => 3, 'admin' => 2, 'member' => 1];

    /**
     * Security re-review SHOULD-1: an erased account — its erasure queued or done, or its profile
     * erased — belongs to no organisation here, whatever a late ventSSO retry says.
     */
    public function erased(string $sub): bool
    {
        return DB::table('account_erasures')->where('sub', $sub)->exists()
            || DB::table('user_profiles')->where('sub', $sub)->whereNotNull('erased_at')->exists();
    }

    /** @return list<array{org_id: string, name: string, role: string}> */
    public function of(string $sub): array
    {
        if ($this->erased($sub)) {
            return [];
        }
        $raw = DB::table('user_profiles')->where('sub', $sub)->value('sso_organizations');
        $orgs = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($orgs)) {
            return [];
        }
        $guests = DB::table('account_org_guests')->where('sub', $sub)->pluck('org_id')->map(fn ($id): string => (string) $id)->all();

        return array_values(array_map(fn (array $o): array => [
            'org_id' => (string) $o['id'],
            'name' => (string) ($o['name'] ?? ''),
            'role' => $o['role'] === 'member' && in_array((string) $o['id'], $guests, true) ? 'guest' : (string) $o['role'],
        ], array_filter($orgs, fn ($o): bool => is_array($o) && isset($o['id'], $o['role']))));
    }

    /**
     * The sign-in's `organizations` claim replaces what was known.
     *
     * @param  array<int, mixed>  $claim
     */
    public function remember(string $sub, array $claim): void
    {
        $orgs = [];
        foreach ($claim as $o) {
            if (! is_array($o) || ! isset($o['id'])) {
                continue;
            }
            $roles = array_values(array_filter((array) ($o['roles'] ?? []), fn ($r): bool => is_string($r) && isset(self::RANK[$r])));
            usort($roles, fn (string $a, string $b): int => self::RANK[$b] <=> self::RANK[$a]);
            if ($roles !== []) {
                $orgs[] = ['id' => (string) $o['id'], 'name' => (string) ($o['name'] ?? ''), 'role' => $roles[0]];
            }
        }
        $this->store($sub, $orgs);
    }

    /** One membership as ventSSO now has it (null role: it ended). */
    public function apply(string $sub, string $orgId, ?string $role, ?string $name = null): void
    {
        $raw = DB::table('user_profiles')->where('sub', $sub)->value('sso_organizations');
        $orgs = array_values(array_filter(is_string($raw) ? (array) json_decode($raw, true) : [], fn ($o): bool => is_array($o) && (string) ($o['id'] ?? '') !== $orgId));
        if ($role !== null && isset(self::RANK[$role])) {
            $orgs[] = ['id' => $orgId, 'name' => (string) ($name ?? ''), 'role' => $role];
        }
        $this->store($sub, $orgs);
    }

    public function markGuest(string $orgId, string $sub, bool $guest): void
    {
        $guest
            ? DB::table('account_org_guests')->insertOrIgnore(['org_id' => $orgId, 'sub' => $sub, 'created_at' => now()])
            : DB::table('account_org_guests')->where('org_id', $orgId)->where('sub', $sub)->delete();
    }

    /** @param  list<array{id: string, name: string, role: string}>  $orgs */
    private function store(string $sub, array $orgs): void
    {
        if ($this->erased($sub)) {
            return; // SHOULD-1: nothing is remembered for an erased account
        }
        DB::table('user_profiles')->where('sub', $sub)->update(['sso_organizations' => json_encode($orgs, JSON_THROW_ON_ERROR), 'sso_organizations_at' => now()]);
    }
}

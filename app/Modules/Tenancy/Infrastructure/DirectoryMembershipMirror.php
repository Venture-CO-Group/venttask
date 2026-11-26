<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Infrastructure;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Membership;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class DirectoryMembershipMirror implements MembershipMirror
{
    public function __construct(
        private readonly IdentityDirectory $directory,
        private readonly WorkspaceScope $scope,
        private readonly ConnectionInterface $db,
    ) {}

    public function syncFor(string $sub): array
    {
        $organisations = [];
        foreach ($this->directory->membershipsFor($sub) as $membership) {
            if (! in_array($membership['role'], Membership::ROLES, true)) {
                Log::warning('membership_role_ignored', ['event' => 'membership_role_ignored', 'org_id' => $membership['org_id']]);

                continue;
            }
            $organisations[$membership['org_id']] = $membership;
        }

        $known = [];
        if ($organisations !== []) {
            foreach ($this->db->select('select org_id, id, slug from venttask_workspaces_for_orgs(?::text[])', [self::pgArray(array_keys($organisations))]) as $row) {
                $known[(string) $row->org_id] = ['id' => (string) $row->id, 'slug' => (string) $row->slug];
            }
        }

        $memberships = [];
        $new = [];
        foreach ($organisations as $orgId => $organisation) {
            if (! isset($known[$orgId])) {
                $new[$orgId] = ['id' => (string) Str::ulid(), 'slug' => self::slugFor($organisation['name'])];
            }
            $workspace = $known[$orgId] ?? $new[$orgId];
            $memberships[] = new Membership($workspace['id'], (string) $orgId, $workspace['slug'], $organisation['name'], $organisation['role']);
        }

        $current = array_map(
            fn (object $row): string => (string) $row->workspace_id,
            $this->db->select('select workspace_id from venttask_member_workspaces(?)', [$sub]),
        );
        $kept = array_map(fn (Membership $m): string => $m->workspaceId, $memberships);
        $lost = array_values(array_diff($current, $kept));

        $touched = array_values(array_unique([...$kept, ...$lost]));
        if ($touched === []) {
            return [];
        }

        // The scope is the set of workspaces ventSSO just told the server about (plus the ones
        // this account lost) — computed here, never taken from the client.
        $this->scope->run(WorkspaceContext::personal($sub, $touched), function () use ($sub, $memberships, $new, $lost): void {
            $now = now();

            foreach ($memberships as $membership) {
                if (isset($new[$membership->orgId])) {
                    $this->db->table('workspaces')->insert([
                        'id' => $membership->workspaceId,
                        'org_id' => $membership->orgId,
                        'slug' => $membership->slug,
                        'name' => $membership->name,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $this->db->table('workspaces')->where('id', $membership->workspaceId)
                        ->where('name', '!=', $membership->name)
                        ->update(['name' => $membership->name, 'updated_at' => $now]);
                }

                $this->db->table('workspace_members')->upsert([[
                    'id' => (string) Str::ulid(),
                    'workspace_id' => $membership->workspaceId,
                    'sub' => $sub,
                    'role' => $membership->role,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]], ['workspace_id', 'sub'], ['role', 'updated_at']);
            }

            if ($lost !== []) {
                $this->db->table('workspace_members')->where('sub', $sub)->whereIn('workspace_id', $lost)->delete();
            }
        });

        return $memberships;
    }

    private static function slugFor(string $name): string
    {
        $base = Str::limit(Str::slug($name), 40, '') ?: 'workspace';

        return $base.'-'.Str::lower(Str::random(6));
    }

    /** @param list<string> $values */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(fn (string $v): string => '"'.addcslashes($v, '"\\').'"', $values)).'}';
    }
}

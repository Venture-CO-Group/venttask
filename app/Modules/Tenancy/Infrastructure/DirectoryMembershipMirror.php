<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Infrastructure;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\Events\MemberRoleChanged;
use App\Modules\Tenancy\Domain\Events\MembershipChanged;
use App\Modules\Tenancy\Domain\Membership;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class DirectoryMembershipMirror implements MembershipMirror
{
    /** Membership changes are made in ventSSO; the member is the subject, not the actor. */
    private const ACTOR = 'system:ventsso';

    public function __construct(
        private readonly IdentityDirectory $directory,
        private readonly WorkspaceScope $scope,
        private readonly ConnectionInterface $db,
        private readonly Repository $cache,
        private readonly AuditLog $audit,
        private readonly ProjectMemberships $projects,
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

        $known = $this->workspacesFor(array_keys($organisations));

        $missing = array_diff_key($organisations, $known);
        if ($missing !== []) {
            $this->createWorkspaces($sub, $missing);
            // Re-read: a concurrent first sign-in of another member may have created some of them.
            $known = $this->workspacesFor(array_keys($organisations));
        }

        // M6.12: a deleted workspace's organisation stays in ventSSO (owner decision 2026-12-01) and may
        // still list this person. Its row (or tombstone, after the purge) keeps it from being created
        // again above; here it is left out of the live memberships — no addition, no promotion, no name
        // update — so a sign-in or a resync never brings it back. A removal or a demotion in ventSSO
        // still reaches its membership rows (applyToDeleted), so a former owner loses export / restore.
        $ssoRoles = array_map(fn (array $o): string => $o['role'], $organisations);
        foreach ($this->deletedOrgs(array_keys($organisations)) as $orgId) {
            unset($organisations[$orgId]);
        }

        $memberships = [];
        foreach ($organisations as $orgId => $organisation) {
            $workspace = $known[$orgId];
            $memberships[] = new Membership($workspace['id'], (string) $orgId, $workspace['slug'], $organisation['name'], $organisation['role']);
        }

        $current = array_map(
            fn (object $row): string => (string) $row->workspace_id,
            $this->db->select('select workspace_id from venttask_member_workspaces(?)', [$sub]),
        );
        $kept = array_map(fn (Membership $m): string => $m->workspaceId, $memberships);
        $lost = array_values(array_diff($current, $kept));
        $touched = array_values(array_unique([...$kept, ...$lost]));
        /** @var list<array{0: string, 1: string, 2: string}> $roleChanges workspace, from, to (M7.6) */
        $roleChanges = [];
        /** @var list<string> $added workspaces this account was newly mirrored into (seat count: Billing) */
        $added = [];

        if ($touched !== []) {
            // The scope is the set of workspaces ventSSO just reported for this account (plus the
            // ones it lost) — computed here on the server, never taken from the client.
            $this->scope->run(WorkspaceContext::personal($sub, $touched), function () use ($sub, $memberships, $lost, &$roleChanges, &$added): void {
                $now = now();
                $roles = $this->db->table('workspace_members')->where('sub', $sub)->pluck('role', 'workspace_id')->all();

                foreach ($memberships as $membership) {
                    // An unknown name (a membership a webhook just announced) never blanks the workspace's.
                    if ($membership->name !== '') {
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

                    $previous = $roles[$membership->workspaceId] ?? null;
                    if ($previous === null) {
                        $added[] = $membership->workspaceId;
                        $this->audit->record('membership.added', $membership->workspaceId, 'member', $sub, null, ['role' => $membership->role], self::ACTOR);
                    } elseif ($previous !== $membership->role) {
                        $this->audit->record('membership.role_changed', $membership->workspaceId, 'member', $sub, ['role' => $previous], ['role' => $membership->role], self::ACTOR);
                        $roleChanges[] = [$membership->workspaceId, (string) $previous, $membership->role];
                    }
                }

                if ($lost !== []) {
                    $this->db->table('workspace_members')->where('sub', $sub)->whereIn('workspace_id', $lost)->delete();
                    foreach ($lost as $workspaceId) {
                        $this->audit->record('membership.removed', $workspaceId, 'member', $sub, ['role' => $roles[$workspaceId] ?? null], null, self::ACTOR);
                        // Removed in ventSSO (not through Members): their project memberships go too,
                        // as ManageMembers does — a later return must not bring private projects back.
                        $system = WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner');
                        $this->scope->run($system, fn (): int => $this->projects->forget($system, $sub));
                    }
                }
            });
        }

        $this->applyToDeleted($sub, $ssoRoles);

        $this->cache->forever(MembershipMirror::SYNCED_AT_KEY.$sub, now()->getTimestamp());
        foreach ($lost as $workspaceId) {
            event(new MemberLeft($workspaceId, $sub, count($memberships)));
        }
        foreach ($roleChanges as [$workspaceId, $from, $to]) {
            event(new MemberRoleChanged($workspaceId, $sub, $from, $to));
        }
        // Newly mirrored members raise no MemberJoined (nobody accepted anything here); the seat count still moves.
        foreach ($added as $workspaceId) {
            event(new MembershipChanged($workspaceId));
        }

        return $memberships;
    }

    /**
     * @param  list<string|int>  $orgIds
     * @return array<string, array{id: string, slug: string}>
     */
    private function workspacesFor(array $orgIds): array
    {
        if ($orgIds === []) {
            return [];
        }

        $known = [];
        foreach ($this->db->select('select org_id, id, slug from venttask_workspaces_for_orgs(?::text[])', [self::pgArray(array_map('strval', $orgIds))]) as $row) {
            $known[(string) $row->org_id] = ['id' => (string) $row->id, 'slug' => (string) $row->slug];
        }

        return $known;
    }

    /** Lower = fewer rights; only a move down (or out) is applied to a deleted workspace. */
    private const RANK = ['guest' => 0, 'member' => 1, 'admin' => 2, 'owner' => 3];

    /**
     * M6.12 (review B1): the account's memberships in deleted, not yet erased workspaces follow ventSSO
     * downwards only — gone there: the row goes; a lower role there: the row is demoted. Never added,
     * never promoted, never renamed (the workspace stays deleted until its owner restores it).
     *
     * @param  array<string|int, string>  $ssoRoles  org id => the role ventSSO reports now
     */
    private function applyToDeleted(string $sub, array $ssoRoles): void
    {
        // No MemberRoleChanged / MemberLeft here on purpose: a deleted workspace's API keys were all
        // revoked with it (WorkspaceDeleted) and a restore does not bring them back (M7.6).
        $changes = [];
        foreach ($this->db->select('select workspace_id, org_id, role from venttask_deleted_memberships_of(?)', [$sub]) as $row) {
            $now = $ssoRoles[(string) $row->org_id] ?? null;
            if ($now === null || (self::RANK[$now] ?? -1) < (self::RANK[(string) $row->role] ?? -1)) {
                $changes[(string) $row->workspace_id] = ['from' => (string) $row->role, 'to' => $now];
            }
        }
        if ($changes === []) {
            return;
        }

        $this->scope->run(WorkspaceContext::personal($sub, array_keys($changes)), function () use ($sub, $changes): void {
            foreach ($changes as $workspaceId => $change) {
                $members = $this->db->table('workspace_members')->where('workspace_id', $workspaceId)->where('sub', $sub);
                if ($change['to'] === null) {
                    $members->delete();
                    $this->audit->record('membership.removed', $workspaceId, 'member', $sub, ['role' => $change['from']], null, self::ACTOR);
                } else {
                    $members->update(['role' => $change['to'], 'updated_at' => now()]);
                    $this->audit->record('membership.role_changed', $workspaceId, 'member', $sub, ['role' => $change['from']], ['role' => $change['to']], self::ACTOR);
                }
            }
        });
    }

    /**
     * @param  list<string|int>  $orgIds
     * @return list<string>
     */
    private function deletedOrgs(array $orgIds): array
    {
        if ($orgIds === []) {
            return [];
        }

        return array_map(
            fn (object $row): string => (string) $row->org_id,
            $this->db->select('select org_id from venttask_deleted_org_ids(?::text[])', [self::pgArray(array_map('strval', $orgIds))]),
        );
    }

    /** @param array<string|int, array{org_id: string, name: string, role: string}> $organisations */
    private function createWorkspaces(string $sub, array $organisations): void
    {
        $rows = [];
        foreach ($organisations as $orgId => $organisation) {
            $rows[] = [
                'id' => (string) Str::ulid(),
                'org_id' => (string) $orgId,
                'slug' => self::slugFor($organisation['name']),
                'name' => $organisation['name'],
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        $this->scope->run(WorkspaceContext::personal($sub, array_column($rows, 'id')), function () use ($rows): void {
            // Losing the race to another member's first sign-in is fine (same org); any other
            // conflict, e.g. a slug collision, still fails loudly.
            foreach ($rows as $row) {
                $this->db->insert(
                    'insert into workspaces (id, org_id, slug, name, created_at, updated_at) values (?, ?, ?, ?, ?, ?)
                     on conflict (org_id) do nothing',
                    [$row['id'], $row['org_id'], $row['slug'], $row['name'], $row['created_at'], $row['updated_at']],
                );
            }
        });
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

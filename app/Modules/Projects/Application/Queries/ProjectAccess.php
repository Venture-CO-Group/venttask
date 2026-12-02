<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Domain\MissingWorkspaceContext;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Project visibility and roles — the second layer behind RLS (ADR-0003, spec 5.2):
 * - workspace owner / admin: every project, as project admin;
 * - an explicit project_members row: that role;
 * - a workspace member: workspace-visible projects, with the project's member_default_role;
 * - a guest: only the projects they were added to.
 * An archived project is read-only for everyone (viewer). Another module asks through here.
 */
final class ProjectAccess
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * SQL condition "project {$alias} is visible" with its bindings, for whereRaw / exists.
     *
     * @return array{0: string, 1: list<string>}
     */
    public function visibleSql(WorkspaceContext $context, string $alias = 'projects', bool $liveOnly = true): array
    {
        $role = self::workspaceRole($context);
        $member = "exists (select 1 from project_members pm where pm.project_id = {$alias}.id and pm.sub = ?)";
        $live = $liveOnly ? "{$alias}.deleted_at is null and " : '';

        return match ($role) {
            'owner', 'admin' => [$liveOnly ? "{$alias}.deleted_at is null" : 'true', []],
            'member' => ["{$live}({$alias}.visibility = 'workspace' or {$member})", [$context->sub]],
            default => ["{$live}{$member}", [$context->sub]],
        };
    }

    /**
     * SQL condition "the user is project admin of {$alias}" (manage, restore) — trashed or archived alike.
     *
     * @return array{0: string, 1: list<string>}
     */
    public function manageableSql(WorkspaceContext $context, string $alias = 'projects'): array
    {
        return in_array(self::workspaceRole($context), ['owner', 'admin'], true)
            ? ['true', []]
            : ["exists (select 1 from project_members pm where pm.project_id = {$alias}.id and pm.sub = ? and pm.role = 'admin')", [$context->sub]];
    }

    /** M7.9: whether the project is archived (the caller has checked that it may see it). */
    public function isArchived(string $projectId): bool
    {
        return $this->db->table('projects')->where('id', $projectId)->whereNotNull('archived_at')->exists();
    }

    /** The user's role in the project, or null when they cannot see it (→ 404). */
    public function roleFor(WorkspaceContext $context, string $projectId, bool $withTrashed = false, bool $ignoreArchive = false): ?ProjectRole
    {
        $row = $this->db->selectOne(
            'select p.visibility, p.member_default_role, p.archived_at, p.deleted_at, pm.role
             from projects p left join project_members pm on pm.project_id = p.id and pm.sub = ?
             where p.id = ?',
            [$context->sub, $projectId],
        );
        if ($row === null || ($row->deleted_at !== null && ! $withTrashed)) {
            return null;
        }

        return self::resolve($context, $row, $ignoreArchive);
    }

    /**
     * Roles for several projects at once (no N+1): project id → role, visible ones only.
     *
     * @param  list<string>  $projectIds
     * @return array<string, ProjectRole>
     */
    public function rolesFor(WorkspaceContext $context, array $projectIds): array
    {
        $roles = [];
        foreach (array_chunk(array_values(array_unique($projectIds)), 500) as $chunk) {
            $rows = $this->db->table('projects as p')
                ->leftJoin('project_members as pm', function ($join) use ($context): void {
                    $join->on('pm.project_id', '=', 'p.id')->where('pm.sub', '=', $context->sub);
                })
                ->whereIn('p.id', $chunk)->whereNull('p.deleted_at')
                ->get(['p.id', 'p.visibility', 'p.member_default_role', 'p.archived_at', 'pm.role']);
            foreach ($rows as $row) {
                $role = self::resolve($context, $row);
                if ($role !== null) {
                    $roles[(string) $row->id] = $role;
                }
            }
        }

        return $roles;
    }

    /**
     * M7.2a: of these workspace members, who can see the project — the rule of rolesFor, with two
     * queries for any number of people (the assignee picker's locked rows).
     *
     * @param  list<array{sub: string, role: string}>  $members  workspace members and their workspace roles
     * @return list<string> subs
     */
    public function whoSees(string $workspaceId, string $projectId, array $members): array
    {
        $project = $this->db->table('projects')->where('id', $projectId)->whereNull('deleted_at')->first(['visibility', 'member_default_role', 'archived_at']);
        if ($project === null) {
            return [];
        }
        $explicit = $this->db->table('project_members')->where('project_id', $projectId)->pluck('role', 'sub')->all();
        $out = [];
        foreach ($members as $m) {
            $row = (object) [...(array) $project, 'role' => $explicit[$m['sub']] ?? null];
            if (self::resolve(WorkspaceContext::scoped($m['sub'], $workspaceId, $m['role']), $row) !== null) {
                $out[] = $m['sub'];
            }
        }

        return $out;
    }

    private static function resolve(WorkspaceContext $context, object $row, bool $ignoreArchive = false): ?ProjectRole
    {
        $explicit = $row->role !== null ? ProjectRole::from((string) $row->role) : null;
        $role = match (self::workspaceRole($context)) {
            'owner', 'admin' => ProjectRole::Admin,
            'member' => $explicit ?? ($row->visibility === 'workspace' ? ProjectRole::from((string) $row->member_default_role) : null),
            // A guest never administers a project (spec 5.1) — also when they were made a guest
            // after becoming its admin, or accepted an older invitation that said so.
            default => $explicit === ProjectRole::Admin ? ProjectRole::Editor : $explicit,
        };

        // Archived: read-only, but still visible (spec 8.5).
        return $role !== null && $row->archived_at !== null && ! $ignoreArchive ? ProjectRole::Viewer : $role;
    }

    public static function canCreate(WorkspaceContext $context): bool
    {
        return in_array(self::workspaceRole($context), ['owner', 'admin', 'member'], true);
    }

    private static function workspaceRole(WorkspaceContext $context): string
    {
        if (! $context->isScoped() || $context->role === null) {
            throw new MissingWorkspaceContext('Project access needs a workspace-scoped context.');
        }

        return $context->role;
    }

    /**
     * Of these project ids, the ones $context may see right now — the check after a search.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function visibleIds(WorkspaceContext $context, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        [$sql, $bindings] = $this->visibleSql($context, 'p');

        return array_map(fn (object $r): string => trim((string) $r->id), $this->db->select(
            "select p.id from projects p where p.workspace_id = ? and p.id = any(?::char(26)[]) and {$sql}",
            [$context->workspaceId, '{'.implode(',', $ids).'}', ...$bindings],
        ));
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * Project settings · Members (spec 5.2, Figma 115:5864): project admins add workspace members with
 * a project role, change it, or take it away (undoable). Workspace owners and admins are project
 * admins everywhere — shown, locked.
 */
final class ManageProjectMembers
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly ProjectMemberships $memberships,
        private readonly WorkspaceMembers $workspace,
        private readonly ProfileNames $names,
        private readonly AccountSettings $accounts,
        private readonly UndoTokens $undo,
        private readonly MembershipRole $roles,
    ) {}

    /** @return list<array{sub: string, name: string, email: string|null, workspace_role: string, role: string, locked: bool, added_at: string|null}> */
    public function list(WorkspaceContext $context, string $projectId): array
    {
        $this->requireAdmin($context, $projectId);
        $roles = [];
        foreach ($this->workspace->handle($context) as $member) {
            $roles[$member['sub']] = $member['role'];
        }
        $rows = $this->db->table('project_members')->where('project_id', $projectId)->get(['sub', 'role', 'created_at'])->keyBy('sub');
        $subs = array_values(array_unique([...array_keys(array_filter($roles, fn (string $r): bool => in_array($r, ['owner', 'admin'], true))), ...$rows->keys()->map(fn ($s): string => (string) $s)->all()]));
        $names = $this->names->of($subs);
        $contacts = $this->accounts->contacts($subs);
        $order = ['admin' => 0, 'editor' => 1, 'commenter' => 2, 'viewer' => 3];
        // Others' addresses only for workspace owners and admins (H27 (2)); a project admin who is a
        // plain member sees their own (M5.6 security S10).
        $seesEmails = in_array($context->role, ['owner', 'admin'], true);
        $list = array_map(function (string $sub) use ($roles, $rows, $names, $contacts, $seesEmails, $context): array {
            $locked = in_array($roles[$sub] ?? '', ['owner', 'admin'], true);

            return [
                'sub' => $sub, 'name' => $names[$sub] ?? '', 'email' => $seesEmails || $sub === $context->sub ? ($contacts[$sub]['email'] ?? null) : null, 'workspace_role' => $roles[$sub] ?? 'guest',
                'role' => $locked ? 'admin' : (string) $rows[$sub]->role, 'locked' => $locked, 'added_at' => isset($rows[$sub]) ? (string) $rows[$sub]->created_at : null,
            ];
        }, array_values(array_filter($subs, fn (string $s): bool => isset($roles[$s]))));
        usort($list, fn (array $a, array $b): int => [$order[$a['role']] ?? 9, mb_strtolower($a['name'])] <=> [$order[$b['role']] ?? 9, mb_strtolower($b['name'])]);

        return $list;
    }

    public function set(WorkspaceContext $context, string $projectId, string $sub, string $role): void
    {
        $this->requireAdmin($context, $projectId);
        if (ProjectRole::tryFrom($role) === null) {
            throw ValidationException::withMessages(['role' => 'errors.member_role']);
        }
        $workspaceRole = $this->roles->of($sub, (string) $context->workspaceId);
        if ($workspaceRole === null) {
            throw ValidationException::withMessages(['sub' => 'errors.project_member_unknown']); // invite them first
        }
        if (in_array($workspaceRole, ['owner', 'admin'], true)) {
            throw new Forbidden; // they are project admins everywhere
        }
        if ($workspaceRole === 'guest' && $role === ProjectRole::Admin->value) {
            throw ValidationException::withMessages(['role' => 'errors.guest_project_admin']); // a guest never administers a project
        }
        $this->memberships->grant($context, $projectId, $sub, $role);
    }

    public function remove(WorkspaceContext $context, string $projectId, string $sub): IssuedUndo
    {
        $this->requireAdmin($context, $projectId);
        $role = $this->db->table('project_members')->where('project_id', $projectId)->where('sub', $sub)->value('role');
        if (! is_string($role)) {
            throw new ResourceNotFound;
        }
        $this->memberships->revoke($context, $projectId, $sub);

        return $this->undo->issue(RestoreProjectMember::class, ['project_id' => $projectId, 'sub' => $sub, 'role' => $role]);
    }

    private function requireAdmin(WorkspaceContext $context, string $projectId): void
    {
        $role = $this->access->roleFor($context, $projectId, ignoreArchive: true);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canManage()) {
            throw new Forbidden;
        }
    }
}

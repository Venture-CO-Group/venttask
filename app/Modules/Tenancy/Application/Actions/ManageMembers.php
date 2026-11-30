<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Tasks\Domain\Contracts\MemberHandover;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\MembershipRefused;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * Roles and membership (spec 5.3–5.4). Every change is made in ventSSO first and then mirrored
 * here; every one is audited with who did it. A workspace never loses its last owner. Removing
 * someone (or leaving) needs an explicit choice for their open tasks: hand them over or leave them
 * unassigned; their tasks, comments and files stay.
 */
final class ManageMembers
{
    public const ROLES = ['admin', 'member', 'guest'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly IdentityDirectory $directory,
        private readonly MembershipMirror $mirror,
        private readonly AuditLog $audit,
        private readonly MemberHandover $tasks,
        private readonly ProjectMemberships $projects,
    ) {}

    public function changeRole(WorkspaceContext $context, string $sub, string $role): void
    {
        $current = $this->roleOf($sub);
        $this->requireManager($context, $current);
        if (! in_array($role, self::ROLES, true)) {
            throw ValidationException::withMessages(['role' => 'errors.member_role']);
        }
        if ($current === 'owner') {
            throw MembershipRefused::lastOwner(); // an owner steps down only by handing ownership over
        }
        if ($current === $role) {
            return;
        }
        $this->directory->changeRole($this->orgId($context), $sub, $role);
        $this->mirror->syncFor($sub);
        $this->audit->record('member.role_changed', $context->workspaceId, 'member', $sub, ['role' => $current], ['role' => $role], $context->sub);
    }

    /** @param  array{mode: string, to?: string|null}  $handover */
    public function remove(WorkspaceContext $context, string $sub, array $handover): void
    {
        if ($sub === $context->sub) {
            throw new Forbidden; // leaving is its own action
        }
        $current = $this->roleOf($sub);
        $this->requireManager($context, $current);
        $this->detach($context, $sub, $current, $handover, 'member.removed');
    }

    /** @param  array{mode: string, to?: string|null}  $handover */
    public function leave(WorkspaceContext $context, array $handover): void
    {
        $this->detach($context, $context->sub, $this->roleOf($context->sub), $handover, 'member.left');
    }

    public function transferOwnership(WorkspaceContext $context, string $to): void
    {
        if ($context->role !== 'owner') {
            throw new Forbidden;
        }
        $target = $this->roleOf($to);
        if ($to === $context->sub || ! in_array($target, ['admin', 'member'], true)) {
            throw ValidationException::withMessages(['to' => 'errors.owner_target']);
        }
        $orgId = $this->orgId($context);
        $this->db->transaction(function () use ($context, $orgId, $to): void {
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:members:'.$context->workspaceId]);
            $this->directory->changeRole($orgId, $to, 'owner');
            $this->directory->changeRole($orgId, $context->sub, 'admin');
        });
        $this->mirror->syncFor($to);
        $this->mirror->syncFor($context->sub);
        $this->audit->record('member.ownership_transferred', $context->workspaceId, 'member', $to, ['role' => $target], ['role' => 'owner', 'from' => $context->sub], $context->sub);
    }

    /**
     * What the remove dialog shows.
     *
     * @return array{open_tasks: int, project_admin: int}
     */
    public function workload(WorkspaceContext $context, string $sub): array
    {
        // Only who may remove this person (or the person themselves, to leave) learns what they hold;
        // for everyone else the member does not exist here — no way to probe who is a member.
        if (! in_array($context->role, ['owner', 'admin'], true) && $sub !== $context->sub) {
            throw new ResourceNotFound;
        }
        $role = $this->roleOf($sub);
        if ($sub !== $context->sub) {
            $this->requireManager($context, $role);
        }

        return ['open_tasks' => $this->tasks->openAssigned($sub), 'project_admin' => $this->projects->adminOf($sub)];
    }

    /** @param  array{mode: string, to?: string|null}  $handover */
    private function detach(WorkspaceContext $context, string $sub, string $role, array $handover, string $action): void
    {
        $to = match ($handover['mode'] ?? null) {
            'reassign' => is_string($handover['to'] ?? null) ? $handover['to'] : throw MembershipRefused::handoverRequired(),
            'unassign' => null,
            default => throw MembershipRefused::handoverRequired(),
        };
        if ($to !== null && ($to === $sub || ! in_array($this->db->table('workspace_members')->where('sub', $to)->value('role'), ['owner', 'admin', 'member'], true))) {
            throw ValidationException::withMessages(['to' => 'errors.handover_target']);
        }
        $this->db->transaction(function () use ($context, $sub, $to, $role, $action): void {
            // One membership change at a time per workspace: two owners leaving at once cannot both
            // pass the "another owner remains" check. Held until the local rows are written.
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:members:'.$context->workspaceId]);
            if ($role === 'owner' && $this->db->table('workspace_members')->where('role', 'owner')->count() <= 1) {
                throw MembershipRefused::lastOwner();
            }
            // ventSSO first: if it refuses, nothing changed here.
            $this->directory->removeMember($this->orgId($context), $sub);
            $handed = $this->tasks->handOver($context, $sub, $to);
            $this->projects->forget($context, $sub);
            // The mirror row goes under the same lock: the next "another owner remains" check must
            // not count someone who has just left (the sync below only confirms it).
            $this->db->table('workspace_members')->where('sub', $sub)->delete();
            $this->audit->record($action, $context->workspaceId, 'member', $sub, ['role' => $role], ['tasks_to' => $to, 'tasks' => $handed], $context->sub);
        });
        $remaining = $this->mirror->syncFor($sub);
        event(new MemberLeft((string) $context->workspaceId, $sub, count($remaining)));
    }

    private function roleOf(string $sub): string
    {
        $role = $this->db->table('workspace_members')->where('sub', $sub)->value('role');
        if (! is_string($role)) {
            throw new ResourceNotFound;
        }

        return $role;
    }

    /** Owners manage everyone; admins everyone but owners; members and guests nobody. */
    private function requireManager(WorkspaceContext $context, string $targetRole): void
    {
        $ok = $context->role === 'owner' || ($context->role === 'admin' && $targetRole !== 'owner');
        if (! $ok) {
            throw new Forbidden;
        }
    }

    private function orgId(WorkspaceContext $context): string
    {
        return (string) $this->db->table('workspaces')->where('id', $context->workspaceId)->value('org_id');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\Workload;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * M6.3 N8: a person's capacity in this workspace (hours per week; the Workload's yardstick).
 * Owners and admins set anyone's, a member their own, a guest nobody's (RoleMatrixTest).
 * Someone who is not a member of the workspace does not exist here (404); for a guest, anyone else.
 */
final class SetMemberCapacity
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
    ) {}

    /**
     * Not a member of the open workspace (RLS): 404. A guest does not see the member list (spec 5.1),
     * so for them everyone but themself does not exist either — no probing who is a member.
     */
    public function requireMember(WorkspaceContext $context, string $sub): void
    {
        if (($context->role === 'guest' && $sub !== $context->sub) || ! $this->db->table('workspace_members')->where('sub', $sub)->exists()) {
            throw new ResourceNotFound;
        }
    }

    public function handle(WorkspaceContext $context, string $sub, int $hours): int
    {
        $this->requireMember($context, $sub);
        $role = (string) $context->role;
        $allowed = in_array($role, ['owner', 'admin'], true) || ($role === 'member' && $sub === $context->sub);
        if (! $allowed) {
            throw new Forbidden;
        }

        return $this->db->transaction(function () use ($context, $sub, $hours): int {
            $before = $this->db->table('member_capacity')->where('sub', $sub)->value('hours_per_week');
            $this->db->table('member_capacity')->upsert(
                [['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'sub' => $sub, 'hours_per_week' => $hours, 'updated_by' => $context->sub, 'created_at' => now(), 'updated_at' => now()]],
                ['workspace_id', 'sub'],
                ['hours_per_week', 'updated_by', 'updated_at'],
            );
            $this->audit->record('member.capacity_set', $context->workspaceId, 'member', $sub, ['hours_per_week' => $before === null ? Workload::DEFAULT_HOURS : (int) $before], ['hours_per_week' => $hours], $context->sub);

            return $hours;
        });
    }
}

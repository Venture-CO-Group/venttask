<?php

declare(strict_types=1);

namespace App\Modules\Projects\Infrastructure;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** project_members, inside the caller's workspace scope (RLS). */
final class DatabaseProjectMemberships implements ProjectMemberships
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Outbox $outbox,
        private readonly AuditLog $audit,
    ) {}

    public function grant(WorkspaceContext $context, string $projectId, string $sub, string $role): void
    {
        if (ProjectRole::tryFrom($role) === null) {
            throw new InvalidArgumentException('Unknown project role.');
        }
        $this->db->table('project_members')->upsert([[
            'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'project_id' => $projectId,
            'sub' => $sub, 'role' => $role, 'created_at' => now(), 'updated_at' => now(),
        ]], ['project_id', 'sub'], ['role', 'updated_at']);
        $this->audit->record('project.member_granted', $context->workspaceId, 'project', $projectId, null, ['sub' => $sub, 'role' => $role], $context->sub);
        $this->outbox->record(new ProjectChanged('members', (string) $context->workspaceId, $projectId, $context->sub));
    }

    public function ensureMember(WorkspaceContext $context, string $projectId, string $sub, string $role): bool
    {
        $added = $this->db->table('project_members')->insertOrIgnore([
            'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'project_id' => $projectId,
            'sub' => $sub, 'role' => $role, 'created_at' => now(), 'updated_at' => now(),
        ]) > 0;
        if ($added) {
            $this->audit->record('project.member_granted', $context->workspaceId, 'project', $projectId, null, ['sub' => $sub, 'role' => $role], $context->sub);
            $this->outbox->record(new ProjectChanged('members', (string) $context->workspaceId, $projectId, $context->sub));
        }

        return $added;
    }

    public function revoke(WorkspaceContext $context, string $projectId, string $sub): void
    {
        $this->db->table('project_members')->where('project_id', $projectId)->where('sub', $sub)->delete();
        $this->audit->record('project.member_removed', $context->workspaceId, 'project', $projectId, ['sub' => $sub], null, $context->sub);
        $this->outbox->record(new ProjectChanged('members', (string) $context->workspaceId, $projectId, $context->sub, '', ['member_removed']));
    }

    public function forget(WorkspaceContext $context, string $sub): int
    {
        $projects = $this->db->table('project_members')->where('sub', $sub)->pluck('project_id')->map(fn ($id): string => trim((string) $id))->all();
        $this->db->table('project_members')->where('sub', $sub)->delete();
        $this->db->table('view_preferences')->where('sub', $sub)->delete(); // personal rows leave with the person (GDPR)
        // M7.3: so do their personal saved views; a shared view stays with the project.
        $this->db->table('saved_views')->where('owner_sub', $sub)->where('shared', false)->delete();
        $this->db->table('favorites')->where('sub', $sub)->delete();
        $this->db->table('sidebar_preferences')->where('sub', $sub)->delete();
        foreach ($projects as $projectId) {
            $this->audit->record('project.member_removed', $context->workspaceId, 'project', $projectId, ['sub' => $sub], null, $context->sub);
            $this->outbox->record(new ProjectChanged('members', (string) $context->workspaceId, $projectId, $context->sub, '', ['member_removed']));
        }

        return count($projects);
    }

    public function adminOf(string $sub): int
    {
        return $this->db->table('project_members as pm')->join('projects as p', 'p.id', '=', 'pm.project_id')
            ->whereNull('p.deleted_at')->where('pm.sub', $sub)->where('pm.role', 'admin')->count();
    }

    public function counts(): array
    {
        return $this->db->table('project_members as pm')->join('projects as p', 'p.id', '=', 'pm.project_id')->whereNull('p.deleted_at')
            ->groupBy('pm.sub')->selectRaw('pm.sub, count(*) as n')->pluck('n', 'sub')
            ->mapWithKeys(fn ($n, $sub): array => [(string) $sub => (int) $n])->all();
    }
}

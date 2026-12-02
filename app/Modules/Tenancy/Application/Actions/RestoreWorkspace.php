<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\DeletedWorkspaces;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceLimitReached;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;

/**
 * M6.12: within the 30-day window the owner brings a deleted workspace back as it was — members,
 * projects, files, everything (nothing was erased yet). A free workspace counts against its creator's
 * cap again, so a restore over the cap is refused like a creation.
 *
 * Review B1: the owner is checked against the latest ventSSO membership data this app holds (a fresh
 * mirror sync from the stored sign-in claim and webhooks — not a live call to ventSSO), so an owner
 * removed or demoted there cannot restore once that change has reached ventTask. Review B2: the workspace row is locked like the purge locks it; once a
 * purge has started (purge_started_at) the workspace is no longer restorable.
 */
final class RestoreWorkspace
{
    public function __construct(
        private readonly DeletedWorkspaces $deleted,
        private readonly MembershipMirror $mirror,
        private readonly WorkspaceScope $scope,
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
    ) {}

    /** @return array{slug: string} */
    public function handle(string $sub, string $workspaceId): array
    {
        $this->mirror->syncFor($sub);
        $found = $this->deleted->forOwner($sub, $workspaceId) ?? throw new ResourceNotFound;

        return $this->db->transaction(function () use ($found, $sub, $workspaceId): array {
            $creator = $found['created_by_sub'];
            if ($found['plan'] === 'free' && $creator !== null) {
                // The same lock as CreateWorkspace: a restore and a creation cannot race past the cap.
                $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:create-workspace:'.$creator]);
                if ((int) $this->db->selectOne('select venttask_free_workspaces_created_by(?) as c', [$creator])->c >= WorkspaceLimitReached::FREE_WORKSPACES_PER_ACCOUNT) {
                    throw WorkspaceLimitReached::make();
                }
            }

            return $this->scope->run($found['context'], function () use ($sub, $workspaceId): array {
                // The purge's own lock: whoever comes second sees the other's mark.
                $row = $this->db->table('workspaces')->where('id', $workspaceId)->lockForUpdate()->first(['slug', 'deleted_at', 'purge_started_at', 'purged_at']);
                if ($row === null || $row->deleted_at === null || $row->purge_started_at !== null || $row->purged_at !== null) {
                    throw new ResourceNotFound;
                }
                $this->db->table('workspaces')->where('id', $workspaceId)->update(['deleted_at' => null, 'deleted_by' => null, 'updated_at' => now()]);
                $this->audit->record('workspace.restored', $workspaceId, 'workspace', $workspaceId, null, null, $sub);
                Log::info('workspace_restored', ['event' => 'workspace_restored', 'workspace_id' => $workspaceId]);

                return ['slug' => (string) $row->slug];
            });
        });
    }
}

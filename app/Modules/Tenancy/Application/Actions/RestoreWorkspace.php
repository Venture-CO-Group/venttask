<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\DeletedWorkspaces;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceLimitReached;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;

/**
 * M6.12: within the 30-day window the owner brings a deleted workspace back as it was — members,
 * projects, files, everything (nothing was erased yet). A free workspace counts against its creator's
 * cap again, so a restore over the cap is refused like a creation.
 */
final class RestoreWorkspace
{
    public function __construct(
        private readonly DeletedWorkspaces $deleted,
        private readonly WorkspaceScope $scope,
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
    ) {}

    /** @return array{slug: string} */
    public function handle(string $sub, string $workspaceId): array
    {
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
                $restored = $this->db->table('workspaces')->where('id', $workspaceId)->whereNotNull('deleted_at')->whereNull('purged_at')
                    ->update(['deleted_at' => null, 'deleted_by' => null, 'updated_at' => now()]);
                if ($restored === 0) {
                    throw new ResourceNotFound; // purged or restored in the meantime
                }
                $this->audit->record('workspace.restored', $workspaceId, 'workspace', $workspaceId, null, null, $sub);
                Log::info('workspace_restored', ['event' => 'workspace_restored', 'workspace_id' => $workspaceId]);

                return ['slug' => (string) $this->db->table('workspaces')->where('id', $workspaceId)->value('slug')];
            });
        });
    }
}

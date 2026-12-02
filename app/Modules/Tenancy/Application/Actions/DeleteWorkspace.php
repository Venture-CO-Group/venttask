<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\DeletedWorkspaces;
use App\Modules\Tenancy\Domain\Events\WorkspaceDeleted;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use App\Modules\Tenancy\Domain\WorkspaceNameMismatch;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;

/**
 * M6.12 (spec 5.1, 18): the owner — and only the owner — deletes the workspace, after typing its name
 * (rule 4: one of the four confirmation dialogs). From this moment every member, the owner too, gets
 * 404 on it and it leaves every list, search, notification, feed, form and link (the server-side
 * lookups skip a deleted workspace). For 30 days the owner may still export or restore it; then
 * PurgeWorkspaces erases its rows and files.
 *
 * The ventSSO organisation is not touched (identity is ventSSO's, rule 3; owner decision 2026-12-01:
 * the organisations stay) — ventTask only detaches from it. TODO ventPay: a paid plan's subscription
 * is not cancelled here (billing is Null today; HUMAN-QUEUE).
 */
final class DeleteWorkspace
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
    ) {}

    /** @return array{purge_after: string} */
    public function handle(WorkspaceContext $context, string $typedName): array
    {
        if ($context->role !== 'owner') {
            throw new Forbidden;
        }
        $workspaceId = (string) $context->workspaceId;
        $workspace = $this->db->table('workspaces')->where('id', $workspaceId)->whereNull('deleted_at')->first(['name']);
        if ($workspace === null) {
            throw new ResourceNotFound;
        }
        if (trim($typedName) !== trim((string) $workspace->name)) {
            throw WorkspaceNameMismatch::make();
        }

        $now = now();
        $this->db->table('workspaces')->where('id', $workspaceId)->whereNull('deleted_at')
            ->update(['deleted_at' => $now, 'deleted_by' => $context->sub, 'updated_at' => $now]);
        $purgeAfter = DeletedWorkspaces::purgeAfter($now->toIso8601ZuluString());
        $this->audit->record('workspace.deleted', $workspaceId, 'workspace', $workspaceId, null, ['purge_after' => $purgeAfter], $context->sub);
        event(new WorkspaceDeleted($workspaceId, $context->sub)); // M7.6: its API keys are revoked with it
        Log::info('workspace_deleted', ['event' => 'workspace_deleted', 'workspace_id' => $workspaceId]);

        return ['purge_after' => $purgeAfter];
    }
}

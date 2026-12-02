<?php

declare(strict_types=1);

namespace App\Modules\Export\Application\Queries;

use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * The requester's own whole-workspace archives (they hold what that person sees), newest first —
 * Settings · Import & export and, for a deleted workspace, its owner's Deleted workspaces page.
 * Project exports live in the Inbox. Runs inside the workspace's scope; the workspace is named too.
 */
final class WorkspaceExportRuns
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return list<array{id: string, status: string, bytes: int|null, counts: mixed, created_at: string, expires_at: mixed}> */
    public function mine(WorkspaceContext $context): array
    {
        return $this->db->table('export_runs')->where('workspace_id', $context->workspaceId)->where('created_by', $context->sub)->whereNull('project_id')
            ->orderByDesc('created_at')->limit(20)->get()->map(fn (object $r): array => [
                'id' => (string) $r->id, 'status' => (string) $r->status, 'bytes' => $r->bytes === null ? null : (int) $r->bytes,
                'counts' => json_decode((string) ($r->counts ?? 'null'), true), 'created_at' => (string) $r->created_at, 'expires_at' => $r->expires_at,
            ])->values()->all();
    }
}

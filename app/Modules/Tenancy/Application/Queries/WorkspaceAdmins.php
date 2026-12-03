<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** M7.7: the owners and admins of one workspace (who hear about its webhooks). Runs inside its scope. */
final class WorkspaceAdmins
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return list<string> */
    public function of(string $workspaceId): array
    {
        return $this->db->table('workspace_members')->where('workspace_id', $workspaceId)->whereIn('role', ['owner', 'admin'])
            ->orderBy('sub')->pluck('sub')->map(fn ($s): string => (string) $s)->all();
    }
}

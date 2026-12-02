<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Tenancy\Application\Actions\ResyncMembershipsIfStale;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.6 (ADR-0020): someone's membership of one workspace right now — its slug and their role — from
 * the same server-side lookup the scope middleware uses (deleted workspaces never count). Needs no
 * scope: a Bearer key is checked before any. null = not a member (any more).
 */
final class LiveMembership
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ResyncMembershipsIfStale $resync,
    ) {}

    /**
     * As of(), after the same staleness-bounded resync with ventSSO a signed-in request gets: a
     * membership already ended in ventSSO does not live on in the mirror for a key (review S4).
     *
     * @return array{slug: string, role: string}|null
     */
    public function refreshed(string $sub, string $workspaceId): ?array
    {
        $this->resync->handle($sub);

        return $this->of($sub, $workspaceId);
    }

    /** @return array{slug: string, role: string}|null */
    public function of(string $sub, string $workspaceId): ?array
    {
        foreach ($this->db->select('select workspace_id, slug, role from venttask_member_workspaces(?)', [$sub]) as $row) {
            if (trim((string) $row->workspace_id) === $workspaceId) {
                return ['slug' => (string) $row->slug, 'role' => (string) $row->role];
            }
        }

        return null;
    }
}

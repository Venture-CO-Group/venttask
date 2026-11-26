<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Builds a WorkspaceContext from the account's memberships in the database. The only
 * inputs are the authenticated sub and the slug of the route; nothing else from the client.
 */
final class WorkspaceContextResolver
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** null = not a member (or no such workspace): the caller answers 404. */
    public function forWorkspace(string $sub, string $slug): ?WorkspaceContext
    {
        foreach ($this->memberships($sub) as $membership) {
            if ($membership->slug === $slug) {
                return WorkspaceContext::scoped($sub, $membership->workspace_id, $membership->role);
            }
        }

        return null;
    }

    /** By id (realtime channel names carry the id): null = not a member. */
    public function forWorkspaceId(string $sub, string $workspaceId): ?WorkspaceContext
    {
        foreach ($this->memberships($sub) as $membership) {
            if ($membership->workspace_id === $workspaceId) {
                return WorkspaceContext::scoped($sub, $membership->workspace_id, $membership->role);
            }
        }

        return null;
    }

    public function personal(string $sub): WorkspaceContext
    {
        return WorkspaceContext::personal($sub, array_map(
            fn (object $membership): string => $membership->workspace_id,
            $this->memberships($sub),
        ));
    }

    /** @return list<object{workspace_id: string, slug: string, role: string}> */
    private function memberships(string $sub): array
    {
        /** @var list<object{workspace_id: string, slug: string, role: string}> */
        return $this->db->select('select workspace_id, slug, role from venttask_member_workspaces(?)', [$sub]);
    }
}

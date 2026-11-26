<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** The account's current role in one workspace; null = not a member. Runs inside an existing scope. */
final class MembershipRole
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function of(string $sub, string $workspaceId): ?string
    {
        $role = $this->db->table('workspace_members')->where('workspace_id', $workspaceId)->where('sub', $sub)->value('role');

        return is_string($role) ? $role : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** Whether two accounts are members of at least one common workspace (run in the personal scope: RLS filters). */
final class SharesWorkspace
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function handle(string $sub, string $other): bool
    {
        return $this->db->table('workspace_members as a')
            ->join('workspace_members as b', 'b.workspace_id', '=', 'a.workspace_id')
            ->where('a.sub', $sub)->where('b.sub', $other)
            ->exists();
    }
}

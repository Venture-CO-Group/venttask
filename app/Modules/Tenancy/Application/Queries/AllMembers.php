<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** Every account that is a member somewhere — for platform jobs that run per person (daily digest). */
final class AllMembers
{
    /**
     * @param  ConnectionInterface  $db  the owner connection (every workspace)
     * @return list<string>
     */
    public function subs(ConnectionInterface $db): array
    {
        return $db->table('workspace_members')->distinct()->orderBy('sub')->pluck('sub')->map(fn ($s): string => (string) $s)->all();
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * M6.13 review B1: whether a sub is a member of any workspace — before any scope exists (the
 * erasure webhook). Through the owner's SECURITY DEFINER lookup, which answers only about the sub
 * passed in; only a yes / no leaves this class, never a workspace.
 */
final class HasMemberships
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function handle(string $sub): bool
    {
        return $this->db->selectOne('select exists (select 1 from venttask_member_workspaces(?)) as member', [$sub])?->member === true;
    }
}

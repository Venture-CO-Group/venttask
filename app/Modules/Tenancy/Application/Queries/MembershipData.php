<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use Illuminate\Database\ConnectionInterface;

/** The person's workspace memberships, for the personal data export (runs in their personal scope). */
final class MembershipData implements PersonalDataSource
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function section(): string
    {
        return 'workspaces';
    }

    public function for(string $sub): array
    {
        return array_map(fn (object $r): array => ['workspace' => (string) $r->name, 'role' => (string) $r->role, 'member_since' => (string) $r->created_at],
            $this->db->select('select w.name, m.role, m.created_at from workspace_members m join workspaces w on w.id = m.workspace_id where m.sub = ? order by m.created_at', [$sub]));
    }
}

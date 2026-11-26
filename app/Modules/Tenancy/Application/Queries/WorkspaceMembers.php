<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * The people of the open workspace for pickers (assignee). A guest sees only themself: guests do
 * not see the member list (spec 5.1); they cannot assign anyway.
 */
final class WorkspaceMembers
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProfileNames $names,
    ) {}

    /** @return list<array{sub: string, name: string, role: string}> */
    public function handle(WorkspaceContext $context): array
    {
        $rows = $this->db->table('workspace_members')->where('workspace_id', $context->workspaceId)
            ->when($context->role === 'guest', fn ($q) => $q->where('sub', $context->sub))
            ->orderBy('sub')->limit(2000)->get(['sub', 'role']);
        $names = $this->names->of($rows->pluck('sub')->map(fn ($s): string => (string) $s)->all());

        $members = $rows->map(fn (object $r): array => ['sub' => (string) $r->sub, 'name' => $names[(string) $r->sub] ?? '', 'role' => (string) $r->role])->all();
        usort($members, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $members;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Accounts\Application\Queries\OutOfOffice;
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
        private readonly OutOfOffice $away,
    ) {}

    /**
     * `away` (M6.1): out of office today — until when and who covers — for the pickers' warning.
     *
     * @return list<array{sub: string, name: string, role: string, away: array{until: string, message: string|null, delegate: array{sub: string, name: string}|null}|null}>
     */
    public function handle(WorkspaceContext $context): array
    {
        $rows = $this->db->table('workspace_members')->where('workspace_id', $context->workspaceId)
            ->when($context->role === 'guest', fn ($q) => $q->where('sub', $context->sub))
            ->orderBy('sub')->limit(2000)->get(['sub', 'role']);
        $subs = $rows->pluck('sub')->map(fn ($s): string => (string) $s)->all();
        $names = $this->names->of($subs);
        $away = $this->away->activeFor($subs);

        $members = $rows->map(fn (object $r): array => ['sub' => (string) $r->sub, 'name' => $names[(string) $r->sub] ?? '', 'role' => (string) $r->role, 'away' => $away[(string) $r->sub] ?? null])->all();
        usort($members, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $members;
    }
}

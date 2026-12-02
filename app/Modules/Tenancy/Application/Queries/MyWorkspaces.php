<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** The account's workspaces (switcher). Runs inside the personal scope, so RLS is the filter. */
final class MyWorkspaces
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return list<array{id: string, slug: string, name: string, role: string}> */
    public function handle(string $sub): array
    {
        $rows = $this->db->select(
            'select w.id, w.slug, w.name, m.role
             from workspaces w join workspace_members m on m.workspace_id = w.id
             where m.sub = ? and w.deleted_at is null order by w.created_at, w.id',
            [$sub],
        );

        return array_map(fn (object $row): array => [
            'id' => (string) $row->id,
            'slug' => (string) $row->slug,
            'name' => (string) $row->name,
            'role' => (string) $row->role,
        ], $rows);
    }
}

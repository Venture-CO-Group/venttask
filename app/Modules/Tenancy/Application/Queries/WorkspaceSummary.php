<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

final class WorkspaceSummary
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return array{id: string, slug: string, name: string, role: string|null}|null */
    public function handle(WorkspaceContext $context): ?array
    {
        $workspace = $this->db->table('workspaces')->where('id', $context->workspaceId)->first(['id', 'slug', 'name']);
        if ($workspace === null) {
            return null;
        }

        return [
            'id' => (string) $workspace->id,
            'slug' => (string) $workspace->slug,
            'name' => (string) $workspace->name,
            'role' => $context->role,
        ];
    }
}

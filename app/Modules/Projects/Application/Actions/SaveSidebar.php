<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\Sidebar;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * M6.1 N3 / N4 (spec 23.1): a person's own sidebar — favourites, their order, the project and folder
 * order and collapsed folders. Personal settings: not audited (they change nobody's data, as view
 * preferences); only a project the person may see can be starred (404 otherwise, rule 2).
 */
final class SaveSidebar
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly Sidebar $sidebar,
    ) {}

    public function favorite(WorkspaceContext $context, string $projectId): void
    {
        if ($this->access->roleFor($context, $projectId) === null) {
            throw new ResourceNotFound;
        }
        $this->db->statement(
            'insert into favorites (id, workspace_id, project_id, sub, position, created_at)
             values (?, ?, ?, ?, coalesce((select max(position) + 1 from favorites where sub = ?), 0), now())
             on conflict (project_id, sub) do nothing',
            [(string) Str::ulid(), $context->workspaceId, $projectId, $context->sub, $context->sub],
        );
    }

    public function unfavorite(WorkspaceContext $context, string $projectId): void
    {
        if ($this->access->roleFor($context, $projectId) === null) {
            throw new ResourceNotFound;
        }
        $this->db->table('favorites')->where('sub', $context->sub)->where('project_id', $projectId)->delete();
    }

    /** @param  list<string>  $order  ids that are not my favourites are ignored */
    public function orderFavorites(WorkspaceContext $context, array $order): void
    {
        $this->db->transaction(function () use ($context, $order): void {
            foreach (array_values(array_unique($order)) as $position => $projectId) {
                $this->db->table('favorites')->where('sub', $context->sub)->where('project_id', $projectId)->update(['position' => $position]);
            }
        });
    }

    /**
     * @param  array{project_order?: list<string>, folder_order?: list<string>, collapsed?: list<string>}  $changes
     * @return array{project_order: list<string>, folder_order: list<string>, collapsed: list<string>}
     */
    public function preferences(WorkspaceContext $context, array $changes): array
    {
        $prefs = array_merge($this->sidebar->preferences($context), array_map(fn (array $ids): array => array_values(array_unique($ids)), $changes));
        $this->db->statement(
            'insert into sidebar_preferences (id, workspace_id, sub, preferences, created_at, updated_at)
             values (?, ?, ?, ?::jsonb, now(), now())
             on conflict (workspace_id, sub) do update set preferences = excluded.preferences, updated_at = now()',
            [(string) Str::ulid(), $context->workspaceId, $context->sub, json_encode($prefs, JSON_THROW_ON_ERROR)],
        );

        return $prefs;
    }
}

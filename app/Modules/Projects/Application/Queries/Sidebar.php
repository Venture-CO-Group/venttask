<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Domain\Models\ProjectFolder;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.1 N3, N4, U6 (spec 23.1, Figma 136:17418): the sidebar of one workspace for one person —
 * the live projects they may see (icon, colour, folder), their favourites in their order, the
 * folders that hold something they may see (owners and admins: every folder, to fill them), and
 * their own project / folder order and collapsed folders. Nothing about a project they may not see
 * leaves this query (rule 2): not its name, not its folder, not that a folder holds it.
 */
final class Sidebar
{
    public const MAX_PROJECTS = 500;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
    ) {}

    public static function canManageFolders(WorkspaceContext $context): bool
    {
        return in_array($context->role, ['owner', 'admin'], true);
    }

    /**
     * @return array{
     *     projects: list<array{id: string, name: string, color: string|null, icon: string|null, folder_id: string|null, status: string|null, manage: bool}>,
     *     favorites: list<string>,
     *     folders: list<array{id: string, name: string}>,
     *     collapsed: list<string>,
     *     can_manage_folders: bool
     * }
     */
    public function for(WorkspaceContext $context): array
    {
        $prefs = $this->preferences($context);
        $projects = $this->projects($context);
        $visible = array_column($projects, null, 'id');

        $favorites = array_values(array_filter(
            $this->db->table('favorites')->where('sub', $context->sub)->orderBy('position')->orderBy('created_at')->pluck('project_id')->map(fn ($id): string => trim((string) $id))->all(),
            fn (string $id): bool => isset($visible[$id]),
        ));

        $folderIds = $this->visibleFolderIds($context, $projects);
        $folders = ProjectFolder::query()->whereIn('id', $folderIds)->orderBy('position')->orderBy('id')->get(['id', 'name'])
            ->map(fn (ProjectFolder $f): array => ['id' => $f->id, 'name' => $f->name])->all();

        return [
            'projects' => self::ordered($projects, $prefs['project_order']),
            'favorites' => $favorites,
            'folders' => self::ordered($folders, $prefs['folder_order']),
            'collapsed' => array_values(array_intersect($prefs['collapsed'], $folderIds)),
            'can_manage_folders' => self::canManageFolders($context),
        ];
    }

    /**
     * Folders that exist for this person: owners and admins see every one; anyone else only those
     * holding a live project they may see (an empty-for-me folder is hidden — dev note 2).
     *
     * @param  list<array{id: string, folder_id: string|null}>|null  $projects
     * @return list<string>
     */
    public function visibleFolderIds(WorkspaceContext $context, ?array $projects = null): array
    {
        if (self::canManageFolders($context)) {
            return ProjectFolder::query()->pluck('id')->map(fn ($id): string => (string) $id)->all();
        }

        return array_values(array_unique(array_filter(array_column($projects ?? $this->projects($context), 'folder_id'), 'is_string')));
    }

    /** @return list<array{id: string, name: string, color: string|null, icon: string|null, folder_id: string|null, status: string|null, manage: bool}> */
    private function projects(WorkspaceContext $context): array
    {
        // Visibility: the model's default scope (VisibleProjectsScope).
        $projects = Project::query()->whereNull('archived_at')->orderBy('created_at')->orderBy('id')->limit(self::MAX_PROJECTS)
            ->get(['id', 'name', 'color', 'icon', 'folder_id', 'status'])->all();
        $roles = $this->access->rolesFor($context, array_map(fn (Project $p): string => $p->id, $projects));

        return array_map(fn (Project $p): array => [
            'id' => $p->id, 'name' => $p->name, 'color' => $p->color, 'icon' => $p->icon,
            'folder_id' => is_string($p->folder_id) ? trim($p->folder_id) : null,
            // M6.3 N6: the status dot.
            'status' => $p->status,
            'manage' => ($roles[$p->id] ?? null)?->canManage() ?? false,
        ], $projects);
    }

    /** @return array{project_order: list<string>, folder_order: list<string>, collapsed: list<string>} */
    public function preferences(WorkspaceContext $context): array
    {
        $json = $this->db->table('sidebar_preferences')->where('sub', $context->sub)->value('preferences');
        $data = is_string($json) ? json_decode($json, true) : null;
        $list = fn (string $key): array => is_array($data) && is_array($data[$key] ?? null) ? array_values(array_filter($data[$key], 'is_string')) : [];

        return ['project_order' => $list('project_order'), 'folder_order' => $list('folder_order'), 'collapsed' => $list('collapsed')];
    }

    /**
     * The person's order first, then everything they have not placed yet in its default order.
     *
     * @template T of array{id: string}
     *
     * @param  list<T>  $items
     * @param  list<string>  $order
     * @return list<T>
     */
    private static function ordered(array $items, array $order): array
    {
        $rank = array_flip(array_values(array_unique($order)));
        $default = array_flip(array_column($items, 'id'));
        usort($items, fn (array $a, array $b): int => [isset($rank[$a['id']]) ? 0 : 1, $rank[$a['id']] ?? $default[$a['id']]]
            <=> [isset($rank[$b['id']]) ? 0 : 1, $rank[$b['id']] ?? $default[$b['id']]]);

        return $items;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Projects\Application\Actions\ManageFolders;
use App\Modules\Projects\Application\Actions\SaveSidebar;
use App\Modules\Projects\Application\Queries\Sidebar;
use App\Modules\Projects\Domain\Models\ProjectFolder;
use App\Modules\Projects\Http\Requests\FolderRequest;
use App\Modules\Projects\Http\Requests\SidebarRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** M6.1 N3, N4 (spec 23.1, Figma 136:17418): the sidebar, favourites, folders, a person's order. */
final class SidebarController
{
    public function show(WorkspaceContext $context, Sidebar $sidebar): JsonResponse
    {
        return new JsonResponse(['data' => $sidebar->for($context)]);
    }

    public function preferences(SidebarRequest $request, WorkspaceContext $context, SaveSidebar $save): JsonResponse
    {
        /** @var array{project_order?: list<string>, folder_order?: list<string>, collapsed?: list<string>} $changes */
        $changes = $request->safe()->only(['project_order', 'folder_order', 'collapsed']);

        return new JsonResponse(['data' => $save->preferences($context, $changes)]);
    }

    public function favorite(string $slug, string $project, WorkspaceContext $context, SaveSidebar $save): Response
    {
        $save->favorite($context, $project);

        return response()->noContent();
    }

    public function unfavorite(string $slug, string $project, WorkspaceContext $context, SaveSidebar $save): Response
    {
        $save->unfavorite($context, $project);

        return response()->noContent();
    }

    public function orderFavorites(SidebarRequest $request, WorkspaceContext $context, SaveSidebar $save): Response
    {
        /** @var list<string> $order */
        $order = $request->validated('order') ?? [];
        $save->orderFavorites($context, $order);

        return response()->noContent();
    }

    public function storeFolder(FolderRequest $request, WorkspaceContext $context, ManageFolders $folders): JsonResponse
    {
        return new JsonResponse(['data' => self::folder($folders->create($context, (string) $request->validated('name')))], 201);
    }

    public function updateFolder(FolderRequest $request, string $slug, string $folder, WorkspaceContext $context, ManageFolders $folders): JsonResponse
    {
        return new JsonResponse(['data' => self::folder($folders->rename($context, $folder, (string) $request->validated('name')))]);
    }

    public function destroyFolder(string $slug, string $folder, WorkspaceContext $context, ManageFolders $folders): JsonResponse
    {
        $undo = $folders->delete($context, $folder);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }

    /** @return array{id: string, name: string} */
    private static function folder(ProjectFolder $folder): array
    {
        return ['id' => $folder->id, 'name' => $folder->name];
    }
}

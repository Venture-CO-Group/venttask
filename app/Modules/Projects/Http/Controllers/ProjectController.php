<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Actions\ArchiveProject;
use App\Modules\Projects\Application\Actions\CreateProject;
use App\Modules\Projects\Application\Actions\DeleteProject;
use App\Modules\Projects\Application\Actions\RestoreProject;
use App\Modules\Projects\Application\Actions\UpdateProject;
use App\Modules\Projects\Application\Queries\CopyDestinations;
use App\Modules\Projects\Application\Queries\ListProjects;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Http\Requests\StoreProjectRequest;
use App\Modules\Projects\Http\Requests\UpdateProjectRequest;
use App\Modules\Projects\Http\Resources\ProjectResource;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ProjectController
{
    public function index(Request $request, WorkspaceContext $context, ListProjects $projects, ProjectAccess $access): JsonResponse
    {
        $page = $projects->handle($context, archived: $request->boolean('archived'));
        $roles = $access->rolesFor($context, array_map(fn (Project $p): string => $p->id, $page->items()));

        return new JsonResponse([
            'data' => array_map(fn (Project $p): array => (new ProjectResource($p, $roles[$p->id] ?? null))->resolve($request), $page->items()),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    /** M7.13 (ADR-0026): the "Copy to another workspace" dialog's projects and sections, here. */
    public function destinations(WorkspaceContext $context, CopyDestinations $destinations): JsonResponse
    {
        return new JsonResponse(['projects' => $destinations->handle($context)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function store(StoreProjectRequest $request, WorkspaceContext $context, CreateProject $create, ProjectAccess $access): JsonResponse
    {
        $project = $create->handle($context, $request->validated(), app()->getLocale());

        return (new ProjectResource($project, $access->roleFor($context, $project->id)))->response()->setStatusCode(201);
    }

    public function show(string $slug, string $project, WorkspaceContext $context, ProjectAccess $access): JsonResponse
    {
        $role = $access->roleFor($context, $project);
        $model = $role === null ? null : Project::query()->find($project);
        if ($model === null) {
            throw new ResourceNotFound;
        }

        return (new ProjectResource($model, $role))->response();
    }

    public function update(UpdateProjectRequest $request, string $slug, string $project, WorkspaceContext $context, UpdateProject $update, ProjectAccess $access): JsonResponse
    {
        $model = $update->handle($context, $project, IfMatchRequired::versionFrom($request->header('If-Match')), $request->validated());

        return (new ProjectResource($model, $access->roleFor($context, $model->id)))->response();
    }

    public function destroy(string $slug, string $project, WorkspaceContext $context, DeleteProject $delete): JsonResponse
    {
        $undo = $delete->handle($context, $project);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }

    /** M6.1: archive from the sidebar menu — undoable (dev note 4). */
    public function archive(string $slug, string $project, WorkspaceContext $context, ArchiveProject $archive, ProjectAccess $access): JsonResponse
    {
        ['project' => $model, 'undo' => $undo] = $archive->handle($context, $project);

        return new JsonResponse([
            'data' => (new ProjectResource($model, $access->roleFor($context, $model->id)))->resolve(),
            'undo_token' => $undo->token,
            'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM),
        ]);
    }

    public function restore(string $slug, string $project, WorkspaceContext $context, RestoreProject $restore, ProjectAccess $access): JsonResponse
    {
        $model = $restore->handle($context, $project);

        return (new ProjectResource($model, $access->roleFor($context, $model->id)))->response();
    }
}

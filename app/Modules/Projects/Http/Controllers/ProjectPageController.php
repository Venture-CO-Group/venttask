<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectView;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Inertia\Inertia;
use Inertia\Response;

/** /w/{slug}/p/{project}[/board] — the list and board views; their data comes from the /api/v1 board endpoint. */
final class ProjectPageController
{
    public function __invoke(string $slug, string $project, WorkspaceContext $context, ProjectAccess $access, WorkspaceSummary $workspace, ?string $view = null): Response
    {
        $role = $access->roleFor($context, $project);
        $model = $role === null ? null : Project::query()->find($project);
        if ($model === null) {
            throw new ResourceNotFound;
        }

        return Inertia::render('Project/Show', [
            'workspace' => $workspace->handle($context),
            'project' => ProjectView::of($model, $role),
            'view' => $view === 'board' ? 'board' : 'list',
        ]);
    }
}

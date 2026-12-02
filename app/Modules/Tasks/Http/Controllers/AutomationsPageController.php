<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Inertia\Inertia;
use Inertia\Response;

/**
 * M7.8 (Figma 175:27535, 175:28072): /w/{slug}/p/{project}/automations — whoever sees the project
 * (404 otherwise); the project admin manages there, everyone else reads with a lock note. The list
 * itself comes from the API (GET …/projects/{project}/automations).
 */
final class AutomationsPageController
{
    public function __invoke(string $slug, string $project, WorkspaceContext $context, ProjectAccess $access, ProjectNames $names, WorkspaceSummary $summary): Response
    {
        $role = $access->roleFor($context, $project);
        if ($role === null) {
            throw new ResourceNotFound;
        }

        return Inertia::render('Project/Automations', [
            'workspace' => $summary->handle($context) ?? abort(404),
            'project' => ['id' => $project, 'name' => (string) ($names->of([$project], [])['projects'][$project]['name'] ?? '')],
            'canManage' => $role->canManage(),
        ]);
    }
}

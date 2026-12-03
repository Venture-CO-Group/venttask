<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectView;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Inertia\Inertia;
use Inertia\Response;

/** /w/{slug}/p/{project}[/board|calendar|table|timeline|messages|docs|workload|dashboard] — the project's views; their data comes from /api/v1. */
final class ProjectPageController
{
    public function __invoke(string $slug, string $project, WorkspaceContext $context, ProjectAccess $access, WorkspaceSummary $workspace, Billing $billing, ?string $view = null): Response
    {
        $role = $access->roleFor($context, $project);
        $model = $role === null ? null : Project::query()->find($project);
        if ($model === null) {
            throw new ResourceNotFound;
        }

        $entitlements = $billing->entitlementsFor((string) $context->workspaceId);
        $calendar = $entitlements->enabled('views.calendar');
        $timeline = $entitlements->enabled('views.timeline');

        return Inertia::render('Project/Show', [
            'workspace' => $workspace->handle($context),
            'project' => ProjectView::of($model, $role),
            // M6.3 N8, N9: the Workload and Dashboard tabs; M6.6 E1, E2: Messages and Docs; E3: Forms (project ··· menu; their data is /api/v1).
            'view' => in_array($view, ['board', 'calendar', 'table', 'timeline', 'messages', 'docs', 'workload', 'dashboard', 'forms'], true)
                && ($view !== 'calendar' || $calendar) && ($view !== 'timeline' || $timeline) ? $view : 'list',
            // Plans without the Calendar view (spec 13): the tab says so; nothing else changes.
            'calendarEnabled' => $calendar,
            // M7.5: the Timeline (Business plan, spec 13) — the same rule.
            'timelineEnabled' => $timeline,
            // Archived projects are read-only, but their admins still manage (restore) them.
            'projectAdmin' => $access->roleFor($context, $project, ignoreArchive: true)?->canManage() ?? false,
        ]);
    }

    /**
     * /w/{slug}/projects — the phone's Projects tab (M5.4, Figma 122:11519). The list itself is the
     * shell's (the visible projects with their open counts), so this page adds nothing to it.
     */
    public function index(string $slug, WorkspaceContext $context, WorkspaceSummary $workspace): Response
    {
        return Inertia::render('Project/Index', ['workspace' => $workspace->handle($context)]);
    }

    /** /w/{slug}/p/{project}/settings — project admins only (Figma 115:5565–6271). */
    public function settings(string $slug, string $project, WorkspaceContext $context, ProjectAccess $access, WorkspaceSummary $workspace): Response
    {
        $role = $access->roleFor($context, $project, ignoreArchive: true);
        $model = $role === null ? null : Project::query()->find($project);
        if ($model === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canManage()) {
            throw new Forbidden;
        }

        return Inertia::render('Project/Settings', [
            'workspace' => $workspace->handle($context),
            'project' => ProjectView::of($model, $role),
        ]);
    }
}

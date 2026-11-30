<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Tasks\Application\Queries\Dashboard;
use App\Modules\Tasks\Http\Requests\DashboardRequest;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/** M6.3 N9 — GET …/dashboard[?project=] and the workspace-level page /w/{slug}/dashboard. */
final class DashboardController
{
    public function index(DashboardRequest $request, WorkspaceContext $context, Dashboard $dashboard): JsonResponse
    {
        $project = $request->validated('project');

        return new JsonResponse(['data' => $dashboard->handle($context, is_string($project) ? $project : null)]);
    }

    public function page(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        return Inertia::render('Workspace/Dashboard', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }
}

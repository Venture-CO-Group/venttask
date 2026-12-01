<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Tasks\Application\Actions\SetMemberCapacity;
use App\Modules\Tasks\Application\Queries\Workload;
use App\Modules\Tasks\Http\Requests\CapacityRequest;
use App\Modules\Tasks\Http\Requests\WorkloadRequest;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * M6.3 N8 — the Workload: GET …/workload (people × weeks), PUT …/capacity/{sub}, and the
 * workspace-level page /w/{slug}/workload (the project tab is the project page's).
 * Rescheduling and handing over are the task PATCH (If-Match) — no endpoint of their own.
 */
final class WorkloadController
{
    public function index(WorkloadRequest $request, WorkspaceContext $context, Workload $workload): JsonResponse
    {
        $project = $request->validated('project');
        $from = $request->validated('from');
        $weeks = $request->validated('weeks');

        return new JsonResponse(['data' => $workload->handle($context, is_string($project) ? $project : null, is_string($from) ? $from : null, $weeks === null ? 6 : (int) $weeks)]);
    }

    public function capacity(Request $request, WorkspaceContext $context, SetMemberCapacity $set, string $slug, string $sub): JsonResponse
    {
        // Someone outside the workspace is 404 before anything is validated (never 422 — GuestWalkerTest).
        $set->requireMember($context, $sub);
        $valid = $request->validate(CapacityRequest::RULES);
        $hours = (int) $valid['hours_per_week'];
        $days = isset($valid['working_days']) ? array_map('intval', (array) $valid['working_days']) : null;

        $limit = array_key_exists('task_limit', $valid) ? ($valid['task_limit'] === null ? null : (int) $valid['task_limit']) : false;

        $saved = $set->handle($context, $sub, $hours, $days, $limit);

        return new JsonResponse(['data' => ['sub' => $sub, 'hours_per_week' => $saved['hours_per_week'], 'working_days' => $saved['working_days'], 'task_limit' => $saved['task_limit']]]);
    }

    public function page(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        return Inertia::render('Workspace/Workload', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }
}

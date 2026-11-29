<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class WorkspaceHomeController
{
    public function __invoke(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        $workspace = $summary->handle($context);
        abort_if($workspace === null, 404);

        return Inertia::render('MyDay', ['workspace' => $workspace, 'alone' => $this->alone($context)]);
    }

    /** spec 12 steps 2–4 (Figma 119:8971–119:9133): how to start, a first project, the team. */
    public function welcome(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        $workspace = $summary->handle($context);
        abort_if($workspace === null || ! in_array($context->role, ['owner', 'admin'], true), 404);

        return Inertia::render('Onboarding/Welcome', ['workspace' => $workspace]);
    }

    /** spec 12 step 4: "invite your team" stays on My Day while one is alone in the workspace. */
    private function alone(WorkspaceContext $context): bool
    {
        // Two rows are enough to know (M5 review: not the whole member list on every My Day).
        return $context->role !== 'guest' && DB::table('workspace_members')->limit(2)->count() <= 1;
    }
}

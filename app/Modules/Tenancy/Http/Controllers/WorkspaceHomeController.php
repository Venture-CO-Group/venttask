<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Inertia\Inertia;
use Inertia\Response;

final class WorkspaceHomeController
{
    public function __invoke(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        return Inertia::render('Workspace/Home', ['workspace' => $summary->handle($context)]);
    }
}

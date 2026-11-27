<?php

declare(strict_types=1);

namespace App\Modules\Fields\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Inertia\Inertia;
use Inertia\Response;

/** Settings · Labels (Figma 116:6362), inside the workspace's shell; guests have no such page. */
final class LabelsPageController
{
    public function __invoke(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound;
        }

        return Inertia::render('Settings/Labels', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }
}

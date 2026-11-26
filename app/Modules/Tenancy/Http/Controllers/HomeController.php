<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Tenancy\Application\Queries\WorkspaceToOpen;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class HomeController
{
    public function __invoke(WorkspaceContext $context, WorkspaceToOpen $toOpen): RedirectResponse|Response
    {
        $workspace = $toOpen->handle($context->sub);

        return $workspace === null
            ? Inertia::render('Workspace/Create')
            : redirect('/w/'.$workspace['slug']);
    }
}

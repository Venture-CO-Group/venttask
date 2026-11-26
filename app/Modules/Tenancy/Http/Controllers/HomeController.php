<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Accounts\Domain\UserProfile;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Spec 5.5: sign-in opens the last used workspace; none yet → create one. */
final class HomeController
{
    public function __invoke(WorkspaceContext $context, MyWorkspaces $workspaces): RedirectResponse|Response
    {
        $mine = $workspaces->handle($context->sub);

        if ($mine === []) {
            return Inertia::render('Workspace/Create');
        }

        $lastId = UserProfile::query()->whereKey($context->sub)->value('last_workspace_id');
        $last = collect($mine)->firstWhere('id', $lastId) ?? $mine[0];

        return redirect('/w/'.$last['slug']);
    }
}

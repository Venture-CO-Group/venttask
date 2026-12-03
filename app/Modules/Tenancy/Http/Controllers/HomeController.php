<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Tenancy\Application\Queries\WaitingInvitations;
use App\Modules\Tenancy\Application\Queries\WorkspaceToOpen;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class HomeController
{
    public function __invoke(WorkspaceContext $context, WorkspaceToOpen $toOpen, WaitingInvitations $waiting, AccountSettings $settings): RedirectResponse|Response
    {
        $workspace = $toOpen->handle($context->sub);
        if ($workspace !== null) {
            return redirect('/w/'.$workspace['slug']);
        }

        // M8.0: an invitee who lost the link is not offered "create your workspace" first: one
        // waiting invitation opens; several are listed above the create form (as /workspaces/new).
        $invitations = $waiting->handle($context->sub);
        if (count($invitations) === 1) {
            return redirect('/invitations/'.$invitations[0]['id']);
        }

        return Inertia::render('Workspace/Create', ['invitations' => $invitations, 'workspaceLanguage' => $settings->locale($context->sub)]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Tenancy\Application\Actions\CreateWorkspace;
use App\Modules\Tenancy\Http\Requests\CreateWorkspaceRequest;
use Illuminate\Http\RedirectResponse;

final class CreateWorkspaceController
{
    // TODO M0.6: accept an Idempotency-Key (resource-creating POST, CLAUDE.md conventions).
    public function __invoke(CreateWorkspaceRequest $request, CreateWorkspace $create, AccountSettings $settings): RedirectResponse
    {
        $sub = (string) $request->user()?->getAuthIdentifier();
        $membership = $create->handle($sub, (string) $request->validated('name'), $settings->locale($sub));

        return redirect('/w/'.$membership->slug);
    }
}

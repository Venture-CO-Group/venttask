<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Tenancy\Application\Actions\CreateWorkspace;
use App\Modules\Tenancy\Http\Requests\CreateWorkspaceRequest;
use Illuminate\Http\RedirectResponse;

final class CreateWorkspaceController
{
    public function __invoke(CreateWorkspaceRequest $request, CreateWorkspace $create, AccountSettings $settings): RedirectResponse
    {
        $sub = (string) $request->user()?->getAuthIdentifier();
        $key = $request->header('Idempotency-Key');
        $locale = is_string($request->validated('locale')) ? (string) $request->validated('locale') : $settings->locale($sub);
        $membership = $create->handle($sub, (string) $request->validated('name'), $locale, is_string($key) && $key !== '' ? $key : null);

        // spec 12 steps 2–4: how to start, a first project, the team.
        return redirect('/w/'.$membership->slug.'/welcome');
    }
}

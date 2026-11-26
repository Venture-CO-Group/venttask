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
        $membership = $create->handle($sub, (string) $request->validated('name'), $settings->locale($sub), is_string($key) && $key !== '' ? $key : null);

        return redirect('/w/'.$membership->slug);
    }
}

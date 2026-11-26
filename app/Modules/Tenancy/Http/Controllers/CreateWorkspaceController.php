<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Accounts\Domain\UserProfile;
use App\Modules\Tenancy\Application\Actions\CreateWorkspace;
use App\Modules\Tenancy\Http\Requests\CreateWorkspaceRequest;
use Illuminate\Http\RedirectResponse;

final class CreateWorkspaceController
{
    public function __invoke(CreateWorkspaceRequest $request, CreateWorkspace $create): RedirectResponse
    {
        /** @var UserProfile $user */
        $user = $request->user();
        $membership = $create->handle($user->sub, (string) $request->validated('name'), $user->locale);

        return redirect('/w/'.$membership->slug);
    }
}

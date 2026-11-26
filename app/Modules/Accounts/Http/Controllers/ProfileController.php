<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Application\Actions\UpdateProfile;
use App\Modules\Accounts\Http\Requests\UpdateProfileRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

final class ProfileController
{
    public function update(UpdateProfileRequest $request, UpdateProfile $update): JsonResponse|RedirectResponse
    {
        /** @var array{locale?: string, timezone?: string, week_start?: int|null} $changes */
        $changes = $request->validated();
        $profile = $update->handle((string) $request->user()?->getAuthIdentifier(), $changes);

        // Inertia follows the redirect; the next page carries the new locale — no reload.
        return $request->expectsJson() && ! $request->header('X-Inertia')
            ? new JsonResponse(['profile' => $profile])
            : back(303);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Application\Actions\UpdateProfileDetails;
use App\Modules\Accounts\Application\Queries\ProfileDetails;
use App\Modules\Accounts\Http\Requests\UpdateProfileDetailsRequest;
use App\Modules\Platform\Domain\IfMatchRequired;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Settings · Profile (M6.1): always the signed-in person's own profile — there is no {sub} to aim elsewhere. */
final class ProfileDetailsController
{
    public function show(Request $request, ProfileDetails $details): JsonResponse
    {
        $returnTo = self::returnTo($request);
        $data = $details->of((string) $request->user()?->getAuthIdentifier(), $returnTo);

        return new JsonResponse(['data' => $data], 200, ['ETag' => '"'.$data['version'].'"', 'Cache-Control' => 'no-store, private']);
    }

    public function update(UpdateProfileDetailsRequest $request, UpdateProfileDetails $update): JsonResponse
    {
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        $key = $request->header('Idempotency-Key');
        /** @var array<string, string|null> $changes */
        $changes = $request->validated();
        $data = $update->handle((string) $request->user()?->getAuthIdentifier(), $changes, $version, is_string($key) && $key !== '' ? $key : (string) Str::ulid());

        return new JsonResponse(['data' => $data], 200, ['ETag' => '"'.$data['version'].'"']);
    }

    /** Where ventSSO's "back" goes: the settings tab of the workspace the request came from, on this origin only. */
    private static function returnTo(Request $request): string
    {
        $base = rtrim((string) config('app.url'), '/');
        $path = $request->query('return');

        return is_string($path) && preg_match('#^/w/[a-z0-9-]{1,64}/settings/[a-z-]{1,32}$#', $path) === 1 ? $base.$path : $base.'/';
    }
}

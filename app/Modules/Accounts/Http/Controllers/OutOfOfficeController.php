<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Application\Actions\SetOutOfOffice;
use App\Modules\Accounts\Application\Queries\OutOfOffice;
use App\Modules\Accounts\Http\Requests\OutOfOfficeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Out of office (M6.1): the signed-in person's own, for all their workspaces. */
final class OutOfOfficeController
{
    public function show(Request $request, OutOfOffice $query): JsonResponse
    {
        return new JsonResponse(['data' => $query->mine((string) $request->user()?->getAuthIdentifier())], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function update(OutOfOfficeRequest $request, SetOutOfOffice $set): JsonResponse
    {
        $input = $request->validated();
        foreach (['pause_digest', 'inbox_only'] as $key) {
            if (array_key_exists($key, $input)) {
                $input[$key] = (bool) $input[$key];
            }
        }

        /** @var array{starts_on: string, ends_on: string, message?: string|null, delegate_sub?: string|null, pause_digest?: bool, inbox_only?: bool} $input */
        return new JsonResponse(['data' => $set->handle((string) $request->user()?->getAuthIdentifier(), $input)]);
    }

    public function destroy(Request $request, SetOutOfOffice $set): JsonResponse
    {
        $set->clear((string) $request->user()?->getAuthIdentifier());

        return new JsonResponse(['data' => null]);
    }
}

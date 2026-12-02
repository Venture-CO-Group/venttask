<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Tenancy\Application\Actions\SetPublicBoardSwitch;
use App\Modules\Tenancy\Application\Queries\PublicBoardSwitch;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use App\Modules\Tenancy\Http\Requests\PublicBoardSettingsRequest;
use Illuminate\Http\JsonResponse;

/**
 * M7.9: Settings · General → "Allow public board links". Thin: who reads and who changes it live in
 * PublicBoardSwitch and SetPublicBoardSwitch.
 */
final class PublicBoardSettingsController
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function show(string $slug, WorkspaceContext $context, PublicBoardSwitch $switch): JsonResponse
    {
        return new JsonResponse(['data' => $switch->for($context)], 200, self::NO_STORE);
    }

    public function update(PublicBoardSettingsRequest $request, string $slug, WorkspaceContext $context, SetPublicBoardSwitch $set): JsonResponse
    {
        $enabled = $set->handle($context, $request->boolean('enabled'));

        return new JsonResponse(['data' => ['enabled' => $enabled, 'can_manage' => PublicBoardSwitch::canManage($context)]], 200, self::NO_STORE);
    }
}

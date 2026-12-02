<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Actions\SetPublicBoardSwitch;
use App\Modules\Tenancy\Application\Queries\PublicBoardSwitch;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use App\Modules\Tenancy\Http\Requests\PublicBoardSettingsRequest;
use Illuminate\Http\JsonResponse;

/**
 * M7.9: Settings · General → "Allow public board links". Members read it (their share dialog says
 * why the toggle is off), owners and admins change it; guests have no settings (404).
 */
final class PublicBoardSettingsController
{
    public function show(string $slug, WorkspaceContext $context, PublicBoardSwitch $switch): JsonResponse
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound;
        }

        return self::answer($context, $switch->enabled((string) $context->workspaceId));
    }

    public function update(PublicBoardSettingsRequest $request, string $slug, WorkspaceContext $context, SetPublicBoardSwitch $set): JsonResponse
    {
        return self::answer($context, $set->handle($context, $request->boolean('enabled')));
    }

    private static function answer(WorkspaceContext $context, bool $enabled): JsonResponse
    {
        return new JsonResponse(['data' => ['enabled' => $enabled, 'can_manage' => in_array($context->role, ['owner', 'admin'], true)]], 200, ['Cache-Control' => 'no-store, private']);
    }
}

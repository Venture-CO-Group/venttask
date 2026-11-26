<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use App\Modules\Platform\Application\Actions\RedeemUndoToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class UndoController
{
    public function __invoke(Request $request, string $token, RedeemUndoToken $redeem): JsonResponse
    {
        $redeem->handle((string) $request->user()?->getAuthIdentifier(), $token);

        return new JsonResponse(['undone' => true]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Application\Actions\SaveFocusSession;
use App\Modules\Accounts\Application\Queries\FocusSession;
use App\Modules\Accounts\Http\Requests\FocusSessionRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M6.4 U7: my Pomodoro — read it (a reload, another device) and save its new state. */
final class FocusController
{
    public function show(Request $request, FocusSession $sessions): JsonResponse
    {
        return self::respond($sessions->of((string) $request->user()?->getAuthIdentifier()));
    }

    public function update(FocusSessionRequest $request, SaveFocusSession $save): JsonResponse
    {
        return self::respond($save->handle((string) $request->user()?->getAuthIdentifier(), $request->state()));
    }

    /** @param  array<string, mixed>|null  $session */
    private static function respond(?array $session): JsonResponse
    {
        // The server's clock, so the client counts from the same "now" as the stamp.
        return new JsonResponse(['data' => $session, 'now' => CarbonImmutable::now()->utc()->toIso8601ZuluString()], 200, ['Cache-Control' => 'no-store, private']);
    }
}

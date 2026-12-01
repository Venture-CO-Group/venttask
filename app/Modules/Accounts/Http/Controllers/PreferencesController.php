<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Application\Actions\UpdateUiPreferences;
use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Http\Requests\UpdateUiPreferencesRequest;
use Illuminate\Http\JsonResponse;

/** Appearance (M6.1): theme, density, date format, toast time, reduced motion — the person's own. */
final class PreferencesController
{
    public function update(UpdateUiPreferencesRequest $request, UpdateUiPreferences $update): JsonResponse
    {
        $changes = $request->validated();
        if (isset($changes['pomodoro']) && is_array($changes['pomodoro'])) {
            $pomodoro = $changes['pomodoro'];
            $changes['pomodoro'] = [];
            foreach ($pomodoro as $key => $value) {
                $changes['pomodoro'][$key] = array_key_exists($key, AccountSettings::POMODORO_SWITCHES) ? filter_var($value, FILTER_VALIDATE_BOOLEAN) : (int) $value;
            }
        }
        if (isset($changes['duplicate']) && is_array($changes['duplicate'])) {
            $changes['duplicate'] = array_map(fn (mixed $value): bool => filter_var($value, FILTER_VALIDATE_BOOLEAN), $changes['duplicate']);
        }
        foreach (['toast_seconds' => 'int', 'reduce_motion' => 'bool'] as $key => $type) {
            if (array_key_exists($key, $changes) && $changes[$key] !== null) {
                $changes[$key] = $type === 'int' ? (int) $changes[$key] : (bool) $changes[$key];
            }
        }

        return new JsonResponse(['data' => $update->handle((string) $request->user()?->getAuthIdentifier(), $changes)]);
    }
}

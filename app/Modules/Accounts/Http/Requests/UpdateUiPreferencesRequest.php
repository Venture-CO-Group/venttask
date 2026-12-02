<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Appearance: ventTask's own settings. "light" only while the light theme is switched on (H43). */
final class UpdateUiPreferencesRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $themes = AccountSettings::lightThemeOn() ? AccountSettings::THEMES : array_values(array_diff(AccountSettings::THEMES, ['light']));

        return [
            'theme' => ['sometimes', 'string', Rule::in($themes)],
            'density' => ['sometimes', 'string', Rule::in(AccountSettings::DENSITIES)],
            'date_format' => ['sometimes', 'string', Rule::in(AccountSettings::DATE_FORMATS)],
            'toast_seconds' => ['sometimes', 'integer', Rule::in(AccountSettings::TOAST_SECONDS)],
            'reduce_motion' => ['sometimes', 'nullable', 'boolean'],
            // M6.4 U7: the Pomodoro (all four together).
            'pomodoro' => ['sometimes', 'array:focus,short,long,rounds,log,sound,auto_start'],
            'pomodoro.log' => ['sometimes', 'boolean'],
            'pomodoro.sound' => ['sometimes', 'boolean'],
            'pomodoro.auto_start' => ['sometimes', 'boolean'],
            // M6.13 (H51 (2)): the duplicate dialog's ticks — any of them, each a boolean.
            'duplicate' => ['sometimes', 'array:'.implode(',', array_keys(AccountSettings::DUPLICATE))],
            ...array_merge(...array_map(fn (string $key): array => ["duplicate.{$key}" => ['sometimes', 'boolean']], array_keys(AccountSettings::DUPLICATE))),
            ...array_merge(...array_map(fn (string $key, array $range): array => ["pomodoro.{$key}" => ['required_with:pomodoro', 'integer', 'min:'.$range[0], 'max:'.$range[1]]],
                array_keys(AccountSettings::POMODORO_RANGES), AccountSettings::POMODORO_RANGES)),
        ];
    }
}

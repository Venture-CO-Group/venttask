<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Appearance: ventTask's own settings. "light" only while the light theme is switched on (H43). */
final class UpdateUiPreferencesRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $themes = AccountSettings::lightThemeOn() ? AccountSettings::THEMES : array_values(array_diff(AccountSettings::THEMES, ['light']));

        return [
            'theme' => ['sometimes', 'string', Rule::in($themes)],
            'density' => ['sometimes', 'string', Rule::in(AccountSettings::DENSITIES)],
            'date_format' => ['sometimes', 'string', Rule::in(AccountSettings::DATE_FORMATS)],
            'toast_seconds' => ['sometimes', 'integer', Rule::in(AccountSettings::TOAST_SECONDS)],
            'reduce_motion' => ['sometimes', 'nullable', 'boolean'],
        ];
    }
}

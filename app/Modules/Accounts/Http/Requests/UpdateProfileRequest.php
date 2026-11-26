<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Localization\Domain\SupportedLocale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateProfileRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'locale' => ['sometimes', 'string', Rule::enum(SupportedLocale::class)],
            'timezone' => ['sometimes', 'string', 'timezone:all'],
            'week_start' => ['sometimes', 'nullable', 'integer', Rule::in([0, 1])],
        ];
    }
}

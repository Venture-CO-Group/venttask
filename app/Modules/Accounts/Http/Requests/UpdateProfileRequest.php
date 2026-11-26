<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Localization\Domain\SupportedLocale;
use Closure;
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
            'week_start' => ['sometimes', 'nullable', function (string $attribute, mixed $value, Closure $fail): void {
                // JSON 0 / 1 only (or null): no true, "1" or 1.0 sneaking through loose comparison.
                if ($value !== null && $value !== 0 && $value !== 1) {
                    $fail('validation.in')->translate();
                }
            }],
        ];
    }
}

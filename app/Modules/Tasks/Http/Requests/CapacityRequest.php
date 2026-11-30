<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** M6.3 N8: a person's capacity, whole hours per week. */
final class CapacityRequest extends FormRequest
{
    public const RULES = ['hours_per_week' => ['required', 'integer', 'min:0', 'max:168']];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::RULES;
    }
}

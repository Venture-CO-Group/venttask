<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** M6.3 N8: a person's capacity, whole hours per week. */
final class CapacityRequest extends FormRequest
{
    /** working_days: ISO weekdays (Monday = 1 … Sunday = 7), at least one; absent = unchanged (M6.10). */
    public const RULES = [
        'hours_per_week' => ['required', 'integer', 'min:0', 'max:168'],
        'working_days' => ['sometimes', 'array', 'min:1', 'max:7'],
        'working_days.*' => ['integer', 'distinct', 'between:1,7'],
        // M6.13 (H54 (3)): tasks per week before the count-mode overload signal; null clears it, absent keeps it.
        'task_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999'],
    ];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::RULES;
    }
}

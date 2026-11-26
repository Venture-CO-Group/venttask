<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PlanMyDayRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $ulid = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';

        return [
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'after_id' => ['sometimes', 'nullable', 'string', $ulid],
            'before_id' => ['sometimes', 'nullable', 'string', $ulid],
        ];
    }
}

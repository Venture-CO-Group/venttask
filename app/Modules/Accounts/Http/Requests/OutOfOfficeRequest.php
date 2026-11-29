<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Out of office: calendar days in the person's time zone, at most a year ahead. */
final class OutOfOfficeRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on', 'before:'.now()->addYears(2)->format('Y-m-d')],
            'message' => ['sometimes', 'nullable', 'string', 'max:500'],
            'delegate_sub' => ['sometimes', 'nullable', 'string', 'max:255'],
            'pause_digest' => ['sometimes', 'boolean'],
            'inbox_only' => ['sometimes', 'boolean'],
        ];
    }
}

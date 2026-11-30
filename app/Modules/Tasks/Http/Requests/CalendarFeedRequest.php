<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** M6.8 I1: the feed's choices — which projects (none = every task assigned to me) and descriptions on / off. */
final class CalendarFeedRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'project_ids' => ['sometimes', 'array', 'max:100'],
            'project_ids.*' => ['required', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/', 'distinct'],
            'include_description' => ['sometimes', 'boolean'],
        ];
    }
}

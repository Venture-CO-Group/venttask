<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** M6.2 T9: the task links of one text, resolved for the viewer (at most 50 per request). */
final class TaskRefsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['required', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
        ];
    }

    /** @return list<string> */
    public function ids(): array
    {
        /** @var list<string> $ids */
        $ids = array_values($this->validated('ids'));

        return $ids;
    }
}

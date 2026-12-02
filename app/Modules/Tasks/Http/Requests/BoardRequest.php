<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET …/projects/{project}/tasks — the page cursor, and M7.4's `view=table` (adds the logged time). */
final class BoardRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'cursor' => ['sometimes', 'string', 'max:512'],
            'view' => ['sometimes', Rule::in(['table'])],
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** M7.12: a breakdown or a summary of one task — only the UI's language; the task is in the path. */
final class AssistantTaskRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'locale' => ['sometimes', 'string', Rule::in(['en', 'hu', 'de', 'ru', 'es'])],
        ];
    }
}

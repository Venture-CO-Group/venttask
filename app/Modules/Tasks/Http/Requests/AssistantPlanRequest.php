<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** M6.9: a prompt for "Ask ventTask" (any of the five languages) and the UI's language. */
final class AssistantPlanRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'min:2', 'max:'.(int) config('venttask.ai.max_prompt', 2000)],
            'locale' => ['sometimes', 'string', Rule::in(['en', 'hu', 'de', 'ru', 'es'])],
        ];
    }
}

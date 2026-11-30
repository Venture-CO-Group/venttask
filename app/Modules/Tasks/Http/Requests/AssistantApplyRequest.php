<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Tasks\Application\Actions\AssistantPlans;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * M6.9: Apply — the plan exactly as previewed (op + args; the server compares its hash), the lines
 * kept ticked, and a member picked for an unknown person (line → sub).
 */
final class AssistantApplyRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array', 'max:60'],
            'lines.*' => ['array:op,args'],
            'lines.*.op' => ['required', 'string', Rule::in([...AssistantPlans::OPS, 'invalid'])],
            'lines.*.args' => ['present', 'array'],
            'selected' => ['required', 'array', 'min:1', 'max:60'],
            'selected.*' => ['integer', 'min:0', 'max:59'],
            'picks' => ['sometimes', 'array', 'max:60'],
            'picks.*' => ['string', 'regex:/^[A-Za-z0-9:._@|-]{1,255}$/'],
            'locale' => ['sometimes', 'string', Rule::in(['en', 'hu', 'de', 'ru', 'es'])],
        ];
    }
}

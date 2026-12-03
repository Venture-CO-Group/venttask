<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Tasks\Domain\Assistant\AssistantTools;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * M7.12: "Insert as comment" — the summary exactly as shown (the server compares its hash with the one
 * it recorded) and the task it is about.
 */
final class AssistantInsertSummaryRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $line = ['string', 'max:'.(AssistantTools::SUMMARY_LINE_MAX * 2)];

        return [
            'task_id' => ['required', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
            'summary' => ['required', 'array:bullets,next_steps,open_questions'],
            'summary.bullets' => ['required', 'array', 'min:1', 'max:'.AssistantTools::SUMMARY_LIMITS['bullets']],
            'summary.bullets.*' => $line,
            'summary.next_steps' => ['present', 'array', 'max:'.AssistantTools::SUMMARY_LIMITS['next_steps']],
            'summary.next_steps.*' => $line,
            'summary.open_questions' => ['present', 'array', 'max:'.AssistantTools::SUMMARY_LIMITS['open_questions']],
            'summary.open_questions.*' => $line,
            'locale' => ['sometimes', 'string', Rule::in(['en', 'hu', 'de', 'ru', 'es'])],
        ];
    }
}

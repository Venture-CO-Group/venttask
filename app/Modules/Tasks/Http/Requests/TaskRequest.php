<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Tasks\Domain\TaskType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Create (POST) and change (PATCH) a task — spec 8.1 fields. */
final class TaskRequest extends FormRequest
{
    private const ULID = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');

        return [
            'title' => [$create ? 'required' : 'sometimes', 'string', 'min:1', 'max:500'],
            'assignee_sub' => ['sometimes', 'nullable', 'string', 'max:255'],
            'priority' => ['sometimes', Rule::in(['none', 'low', 'medium', 'high', 'urgent'])],
            'start_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'prohibits:due_at'],
            // A timed due date carries its offset; it is stored in UTC.
            'due_at' => ['sometimes', 'nullable', 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s\Z'],
            // Tiptap JSON; checked in depth against the allowlist (RichText) by the action.
            'description' => ['sometimes', 'nullable', 'array'],
            ...($create ? [
                // M6.2 T2: a milestone or an approval from the start; "Convert to" changes it later.
                'type' => ['sometimes', Rule::in(TaskType::TYPES)],
                'project_id' => ['sometimes', 'nullable', 'string', self::ULID, 'prohibits:parent_id'],
                'section_id' => ['sometimes', 'nullable', 'string', self::ULID],
                'parent_id' => ['sometimes', 'nullable', 'string', self::ULID],
                'after_id' => ['sometimes', 'nullable', 'string', self::ULID],
                'before_id' => ['sometimes', 'nullable', 'string', self::ULID],
            ] : [
                'completed' => ['sometimes', 'boolean'],
                // An RRULE subset (spec 8.4); parsed strictly by the action. null = does not repeat.
                'recurrence' => ['sometimes', 'nullable', 'string', 'max:120'],
                // M6.2 T7: a clean image attachment of this task (checked by the action), or null.
                'cover_file_id' => ['sometimes', 'nullable', 'string', self::ULID],
                // M6.4 T5: the estimate in whole minutes (the panel parses "1h 30m"), null = none.
                'estimate_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            ]),
        ];
    }

    /** @return array<string, mixed> */
    public function taskData(): array
    {
        $data = $this->validated();
        if (isset($data['estimate_minutes'])) {
            $data['estimate_minutes'] = (int) $data['estimate_minutes'];
        }
        if (isset($data['due_at'])) {
            $data['due_at'] = Carbon::parse((string) $data['due_at'])->utc();
        }

        return $data;
    }
}

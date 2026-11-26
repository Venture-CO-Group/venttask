<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Tasks\Application\Actions\BulkTasks;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** The bulk bar: one action, its value, up to 200 tasks. */
final class BulkTaskRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $ulid = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';
        $action = (string) $this->input('action');

        return [
            'action' => ['required', Rule::in(BulkTasks::ACTIONS)],
            'task_ids' => ['required', 'array', 'min:1', 'max:200'],
            'task_ids.*' => ['required', 'string', $ulid, 'distinct'],
            'value' => [$action === 'delete' ? 'sometimes' : 'required', 'array'],
            'value.assignee_sub' => [$action === 'assign' ? 'present' : 'prohibited', 'nullable', 'string', 'max:255'],
            'value.due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'prohibits:value.due_at'],
            'value.due_at' => ['sometimes', 'nullable', 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s\Z'],
            'value.priority' => [$action === 'priority' ? 'required' : 'prohibited', Rule::in(['none', 'low', 'medium', 'high', 'urgent'])],
            'value.completed' => [$action === 'complete' ? 'required' : 'prohibited', 'boolean'],
            'value.project_id' => [$action === 'move' ? 'required' : 'prohibited', 'string', $ulid],
            'value.section_id' => ['sometimes', 'nullable', 'string', $ulid],
        ];
    }

    /** @return array<string, mixed> */
    public function value(): array
    {
        $value = (array) ($this->validated('value') ?? []);
        if (isset($value['due_at'])) {
            $value['due_at'] = Carbon::parse((string) $value['due_at'])->utc();
        }

        return $value;
    }
}

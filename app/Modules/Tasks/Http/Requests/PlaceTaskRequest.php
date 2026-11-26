<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Move a task in a project (section + neighbour) or a subtask among its siblings. */
final class PlaceTaskRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $ulid = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';

        return [
            'project_id' => [$this->routeIs('tasks.projects.store') ? 'required' : 'sometimes', 'nullable', 'string', $ulid],
            'section_id' => ['sometimes', 'nullable', 'string', $ulid],
            'after_id' => ['sometimes', 'nullable', 'string', $ulid],
            'before_id' => ['sometimes', 'nullable', 'string', $ulid],
        ];
    }
}

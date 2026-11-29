<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Actions\DuplicateTask;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\TaskType;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** M6.2: convert, approval decision, duplicate, follow-up, reminders — one request per route name. */
final class TaskLevelRequest extends FormRequest
{
    private const ULID = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';

    private const INSTANT = 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.v\Z';

    /** Visibility before validation: a task one cannot see answers 404, never 422 (rules 1, 2). */
    public function authorize(): bool
    {
        $task = (string) $this->route('task');
        if (app(TaskAccess::class)->roleForId(app(WorkspaceContext::class), $task) === null) {
            throw new ResourceNotFound;
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $title = ['required', 'string', 'min:1', 'max:500'];

        return match ($this->route()?->getName()) {
            'tasks.convert' => [
                'to' => ['required', Rule::in(TaskType::CONVERSIONS)],
                'parent_id' => ['sometimes', 'nullable', 'string', self::ULID],
            ],
            'tasks.approval' => [
                'decision' => ['required', Rule::in(TaskType::DECISIONS)],
                'comment' => ['sometimes', 'nullable', 'string', 'max:500'],
            ],
            'tasks.duplicate' => [
                'title' => $title,
                'include' => ['sometimes', 'array:'.implode(',', DuplicateTask::OPTIONS)],
                'include.*' => ['boolean'],
            ],
            'tasks.follow-up' => [
                'title' => $title,
                'assignee_sub' => ['sometimes', 'nullable', 'string', 'max:255'],
                'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'prohibits:due_at'],
                'due_at' => ['sometimes', 'nullable', self::INSTANT],
                'project_id' => ['sometimes', 'nullable', 'string', self::ULID],
                'section_id' => ['sometimes', 'nullable', 'string', self::ULID],
                'complete_original' => ['sometimes', 'boolean'],
            ],
            'tasks.reminders.store' => ['remind_at' => ['required', self::INSTANT]],
            'tasks.reminders.update' => [
                'state' => ['sometimes', Rule::in(['pending', 'done', 'dismissed'])],
                'remind_at' => ['sometimes', self::INSTANT],
            ],
            default => [],
        };
    }

    /** @return array<string, mixed> validated, with instants as UTC Carbon */
    public function levelData(): array
    {
        $data = $this->validated();
        foreach (['due_at', 'remind_at'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = Carbon::parse((string) $data[$key])->utc();
            }
        }

        return $data;
    }
}

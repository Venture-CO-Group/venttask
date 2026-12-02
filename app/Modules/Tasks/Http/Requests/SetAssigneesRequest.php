<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Actions\TaskAssignees;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * M7.2a (ADR-0027): PUT …/tasks/{task}/assignees { assignees: [sub, …] } — the whole ordered list.
 * Visibility and the edit right come before the body: a task one cannot see is 404 and one cannot
 * edit is 403, whatever was sent (never a 422 that tells the route works on it).
 */
final class SetAssigneesRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $role = app(TaskAccess::class)->roleForId(app(WorkspaceContext::class), (string) $this->route('task'));
        if ($role === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canEditTasks()) {
            throw new Forbidden;
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'assignees' => ['present', 'array', 'list', 'max:'.TaskAssignees::MAX],
            'assignees.*' => ['required', 'string', 'max:255', 'distinct'],
        ];
    }

    /** @return list<string> */
    public function assignees(): array
    {
        return array_values(array_map('strval', (array) $this->validated('assignees')));
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Tasks\Application\Actions\ClaudeProjectLinks;
use App\Modules\Tasks\Domain\ClaudeProjectUrl;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * M7.14: the link's two fields (PUT …/projects/{project}/claude-link, …/tasks/{task}/claude-link).
 * Before any rule runs, the subject must be visible to the person: an invisible project or task
 * (another workspace's, a private one) answers 404, never 422 — so the validator cannot be used to
 * probe for ids. The messages are the client's translation keys (errors.*).
 */
final class ClaudeProjectLinkRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $project = $this->route('project');
        $type = is_string($project) ? 'project' : 'task';
        $id = is_string($project) ? $project : (string) $this->route('task');
        app(ClaudeProjectLinks::class)->role(app(WorkspaceContext::class), $type, $id); // 404 when not visible
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'url' => ['required', 'string', 'max:64', function (string $attribute, mixed $value, Closure $fail): void {
                if (! ClaudeProjectUrl::valid($value)) {
                    $fail('errors.claude_project_url');
                }
            }],
            'label' => ['nullable', 'string', 'max:'.ClaudeProjectUrl::LABEL_MAX, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! ClaudeProjectUrl::validLabel($value)) {
                    $fail('errors.claude_project_label');
                }
            }],
        ];
    }
}

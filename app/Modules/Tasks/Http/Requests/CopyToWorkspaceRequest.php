<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Actions\CopyTaskToWorkspace;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Http\FormRequest;

/** M7.13 (ADR-0026): POST …/tasks/{task}/copy-to-workspace. */
final class CopyToWorkspaceRequest extends FormRequest
{
    private const ULID = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';

    /** Visibility before validation (rules 1, 2): a task one cannot see answers 404, never 422. */
    public function authorize(): bool
    {
        if (! app(CopyTaskToWorkspace::class)->visible($this->source(), (string) $this->route('task'))) {
            throw new ResourceNotFound;
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'workspace_id' => ['required', 'string', self::ULID],
            'project_id' => ['nullable', 'string', self::ULID],
            'section_id' => ['nullable', 'string', self::ULID],
            'options' => ['sometimes', 'array:'.implode(',', CopyTaskToWorkspace::OPTIONS)],
            ...array_combine(
                array_map(fn (string $o): string => "options.{$o}", CopyTaskToWorkspace::OPTIONS),
                array_fill(0, count(CopyTaskToWorkspace::OPTIONS), ['sometimes', 'boolean']),
            ),
        ];
    }

    /** The source workspace, resolved from the URL by ScopeToWorkspaceInPhases. */
    public function source(): WorkspaceContext
    {
        $context = $this->attributes->get(WorkspaceContext::class);
        if (! $context instanceof WorkspaceContext) {
            throw new ResourceNotFound;
        }

        return $context;
    }

    /** @return array<string, bool> */
    public function options(): array
    {
        $options = [];
        foreach (CopyTaskToWorkspace::OPTIONS as $option) {
            $options[$option] = $this->boolean("options.{$option}");
        }

        return $options;
    }
}

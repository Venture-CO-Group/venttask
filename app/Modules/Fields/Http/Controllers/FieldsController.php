<?php

declare(strict_types=1);

namespace App\Modules\Fields\Http\Controllers;

use App\Modules\Fields\Application\Actions\ManageFields;
use App\Modules\Fields\Application\Actions\ManageLabels;
use App\Modules\Fields\Application\Actions\SetFieldValue;
use App\Modules\Fields\Application\Actions\TagTasks;
use App\Modules\Fields\Application\Queries\Labels;
use App\Modules\Fields\Application\Queries\TaskExtras;
use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Labels and custom fields (spec 4, 8.3). Thin: the shape is validated here, the rules live in the actions. */
final class FieldsController
{
    private const COLOR = ['string', 'max:32', 'regex:/^[a-z0-9-]+$/'];

    public function labels(WorkspaceContext $context, Labels $labels): JsonResponse
    {
        return new JsonResponse(['data' => $labels->for($context)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function createLabel(Request $request, WorkspaceContext $context, ManageLabels $labels): JsonResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'min:1', 'max:64'], 'color' => ['required', ...self::COLOR]]);

        return new JsonResponse(['data' => $labels->create($context, $input['name'], $input['color'])], 201);
    }

    public function updateLabel(Request $request, WorkspaceContext $context, ManageLabels $labels, string $slug, string $label): JsonResponse
    {
        $labels->update($context, $label, $request->validate(['name' => ['sometimes', 'string', 'min:1', 'max:64'], 'color' => ['sometimes', ...self::COLOR]]));

        return new JsonResponse(['data' => ['id' => $label]]);
    }

    public function deleteLabel(WorkspaceContext $context, ManageLabels $labels, string $slug, string $label): JsonResponse
    {
        return $this->undoable($labels->delete($context, $label), ['id' => $label]);
    }

    public function mergeLabel(Request $request, WorkspaceContext $context, ManageLabels $labels, string $slug, string $label): JsonResponse
    {
        // The action validates the target after it found the label: an unknown label is 404, never 422.
        $into = is_string($request->input('into')) ? (string) $request->input('into') : '';

        return new JsonResponse(['data' => ['id' => $into, 'tasks' => $labels->merge($context, $label, $into)]]);
    }

    public function tagTask(Request $request, WorkspaceContext $context, TagTasks $tags, TaskAccess $access, string $slug, string $task): JsonResponse
    {
        $this->visibleTask($context, $access, $task);
        $input = $request->validate(['label_ids' => ['present', 'array', 'max:'.TagTasks::MAX], 'label_ids.*' => ['string', 'size:26']]);
        $result = $tags->set($context, $task, array_values($input['label_ids']), self::ifMatch($request));

        // /v1: `data` stays the label list; the task's new version is added beside it (and as the ETag).
        return new JsonResponse(['data' => $result['labels'], 'meta' => ['version' => $result['version']]], 200, ['ETag' => '"'.$result['version'].'"']);
    }

    public function projectExtras(WorkspaceContext $context, TaskExtras $extras, string $slug, string $project): JsonResponse
    {
        return new JsonResponse(['data' => $extras->forProject($context, $project)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function taskExtras(WorkspaceContext $context, TaskExtras $extras, string $slug, string $task): JsonResponse
    {
        return new JsonResponse(['data' => $extras->forTask($context, $task)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function createField(Request $request, WorkspaceContext $context, ManageFields $fields, ProjectAccess $access, string $slug, string $project): JsonResponse
    {
        if ($access->roleFor($context, $project) === null) {
            throw new ResourceNotFound; // before any validation: an invisible project must not answer 422
        }
        $input = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:80'],
            'type' => ['required', 'string'],
            'show_on_cards' => ['sometimes', 'boolean'],
            ...$this->optionRules(),
        ]);

        return new JsonResponse(['data' => ['id' => $fields->create($context, $project, $input['name'], $input['type'], array_values($input['options'] ?? []), (bool) ($input['show_on_cards'] ?? false))]], 201);
    }

    public function updateField(Request $request, WorkspaceContext $context, ManageFields $fields, string $slug, string $field): JsonResponse
    {
        $fields->requireVisible($context, $field); // before validation: never 422 for a field one cannot see
        $fields->update($context, $field, $request->validate([
            'name' => ['sometimes', 'string', 'min:1', 'max:80'],
            'show_on_cards' => ['sometimes', 'boolean'],
            'after_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            ...$this->optionRules(),
        ]));

        return new JsonResponse(['data' => ['id' => $field]]);
    }

    public function deleteField(WorkspaceContext $context, ManageFields $fields, string $slug, string $field): JsonResponse
    {
        return $this->undoable($fields->delete($context, $field), ['id' => $field]);
    }

    public function copyField(Request $request, WorkspaceContext $context, ManageFields $fields, string $slug, string $field): JsonResponse
    {
        $fields->requireVisible($context, $field); // before validation: never 422 for a field one cannot see
        $to = (string) $request->validate(['project_id' => ['required', 'string', 'size:26']])['project_id'];

        return new JsonResponse(['data' => ['id' => $fields->copy($context, $field, $to)]], 201);
    }

    public function setValue(Request $request, WorkspaceContext $context, SetFieldValue $set, TaskAccess $access, string $slug, string $task, string $field): JsonResponse
    {
        $this->visibleTask($context, $access, $task);
        $request->validate(['value' => ['present']]);
        $result = $set->handle($context, $task, $field, $request->input('value'), self::ifMatch($request));

        return new JsonResponse(['data' => $result], 200, ['ETag' => '"'.$result['version'].'"']);
    }

    /**
     * Rule 7 on label and field writes (M6.3): the app's own client always sends If-Match; for a
     * /v1 caller it stays optional — requiring it would break the published contract (no header: no
     * check, the version still goes up). Decision in PHASE.md M6.3.
     */
    private static function ifMatch(Request $request): ?int
    {
        $header = $request->header('If-Match');

        return $header === null || $header === '' ? null : IfMatchRequired::versionFrom($header);
    }

    /** Visibility comes before validation: for an invisible task every answer is 404, never 422. */
    private function visibleTask(WorkspaceContext $context, TaskAccess $access, string $taskId): void
    {
        if ($access->roleForId($context, $taskId) === null) {
            throw new ResourceNotFound;
        }
    }

    /** @return array<string, list<mixed>> */
    private function optionRules(): array
    {
        return [
            'options' => ['sometimes', 'array', 'max:'.ManageFields::MAX_OPTIONS],
            'options.*.id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'options.*.name' => ['required', 'string', 'min:1', 'max:80'],
            'options.*.color' => ['sometimes', 'nullable', ...self::COLOR],
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function undoable(IssuedUndo $undo, array $data): JsonResponse
    {
        return new JsonResponse(['data' => $data, 'undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}

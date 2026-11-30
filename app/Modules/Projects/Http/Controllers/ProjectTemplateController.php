<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Actions\ApplyTemplate;
use App\Modules\Projects\Application\Actions\ManageTemplates;
use App\Modules\Projects\Application\Actions\SaveTemplate;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\StarterTemplates;
use App\Modules\Projects\Application\Queries\Templates;
use App\Modules\Projects\Http\Requests\TemplateRequest;
use App\Modules\Projects\Http\Resources\ProjectResource;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** M6.5 T6 (Figma 143:22216, 143:22557, 143:22798): the template gallery, saving, applying, managing. */
final class ProjectTemplateController
{
    public function index(Request $request, WorkspaceContext $context, Templates $templates, StarterTemplates $starters): JsonResponse
    {
        $kind = $request->validate(['kind' => ['sometimes', Rule::in(['project', 'task'])]])['kind'] ?? 'project';
        $data = $templates->list($context, $kind);

        return new JsonResponse([
            'data' => $data,
            'starters' => $kind === 'project' ? $starters->list(app()->getLocale()) : [],
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function summary(string $slug, string $project, WorkspaceContext $context, SaveTemplate $save): JsonResponse
    {
        return new JsonResponse(['data' => $save->summary($context, $project)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function saveProject(Request $request, string $slug, string $project, WorkspaceContext $context, ProjectAccess $access, SaveTemplate $save): JsonResponse
    {
        if ($access->roleFor($context, $project, ignoreArchive: true) === null) {
            throw new ResourceNotFound; // before any validation: an invisible project never answers 422
        }
        $template = $save->project($context, $project, $request->validate(TemplateRequest::save(project: true)));

        return new JsonResponse(['data' => Templates::present($context, $template)], 201);
    }

    public function saveTask(Request $request, string $slug, string $task, WorkspaceContext $context, TaskAccess $access, SaveTemplate $save): JsonResponse
    {
        if ($access->roleForId($context, $task) === null) {
            throw new ResourceNotFound;
        }
        $template = $save->task($context, $task, $request->validate(TemplateRequest::save(project: false)));

        return new JsonResponse(['data' => Templates::present($context, $template)], 201);
    }

    public function newProject(Request $request, WorkspaceContext $context, ApplyTemplate $apply, ProjectAccess $access): JsonResponse
    {
        $input = $request->validate(TemplateRequest::newProject());
        [$project, $undo] = $apply->newProject($context, (string) $input['template'], $input, app()->getLocale());

        return new JsonResponse([
            'data' => (new ProjectResource($project, $access->roleFor($context, $project->id)))->resolve($request),
            'undo_token' => $undo->token,
            'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM),
        ], 201);
    }

    public function applyToProject(Request $request, string $slug, string $project, WorkspaceContext $context, ProjectAccess $access, ApplyTemplate $apply): JsonResponse
    {
        if ($access->roleFor($context, $project) === null) {
            throw new ResourceNotFound;
        }
        $input = $request->validate(TemplateRequest::apply());
        [$taskId, $undo] = $apply->intoProject($context, $project, (string) $input['template_id'], isset($input['section_id']) ? (string) $input['section_id'] : null);

        return new JsonResponse(['data' => ['task_id' => $taskId], 'undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)], 201);
    }

    public function update(TemplateRequest $request, string $slug, string $template, WorkspaceContext $context, ManageTemplates $manage): JsonResponse
    {
        return new JsonResponse(['data' => Templates::present($context, $manage->update($context, $template, $request->validated()))]);
    }

    public function destroy(string $slug, string $template, WorkspaceContext $context, ManageTemplates $manage): JsonResponse
    {
        $undo = $manage->delete($context, $template);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}

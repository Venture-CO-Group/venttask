<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Collaboration\Application\Queries\DocPages;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Actions\ApplyTemplate;
use App\Modules\Projects\Application\Actions\DuplicateProject;
use App\Modules\Projects\Application\Actions\ManageTemplates;
use App\Modules\Projects\Application\Actions\SaveTemplate;
use App\Modules\Projects\Application\Queries\DocTemplateContent;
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
    public function index(Request $request, WorkspaceContext $context, Templates $templates, StarterTemplates $starters, DocTemplateContent $docs): JsonResponse
    {
        // M7.2 (b): kind=doc — the workspace's and the given project's doc templates; the built-in ones with their body.
        $query = $request->validate(['kind' => ['sometimes', Rule::in(['project', 'task', 'doc'])], 'project' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/']]);
        $kind = $query['kind'] ?? 'project';
        // Review: a guest who edits a project's docs starts from the built-in doc templates (never a saved one).
        $data = $kind === 'doc' && ! Templates::canUse($context) ? [] : $templates->list($context, $kind, $query['project'] ?? null);

        return new JsonResponse([
            'data' => $data,
            'starters' => match ($kind) {
                'project' => $starters->list(app()->getLocale()),
                'doc' => $docs->starters(app()->getLocale()),
                default => [],
            },
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    /** M7.2 (b): "Save as template…" on a project doc (Figma 167:26654 dev note 2). */
    public function saveDoc(Request $request, string $slug, string $doc, WorkspaceContext $context, DocPages $pages, SaveTemplate $save, Templates $templates): JsonResponse
    {
        $pages->visible($context, $doc); // an invisible page is 404 before any validation
        /** @var array{name: string, scope: string} $input */
        $input = $request->validate(TemplateRequest::saveDoc());

        return new JsonResponse(['data' => $templates->present($context, $save->doc($context, $doc, $input))], 201);
    }

    public function summary(string $slug, string $project, WorkspaceContext $context, SaveTemplate $save): JsonResponse
    {
        return new JsonResponse(['data' => $save->summary($context, $project)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function saveProject(Request $request, string $slug, string $project, WorkspaceContext $context, ProjectAccess $access, SaveTemplate $save, Templates $templates): JsonResponse
    {
        if ($access->roleFor($context, $project, ignoreArchive: true) === null) {
            throw new ResourceNotFound; // before any validation: an invisible project never answers 422
        }
        $template = $save->project($context, $project, $request->validate(TemplateRequest::save(project: true)));

        return new JsonResponse(['data' => $templates->present($context, $template)], 201);
    }

    public function saveTask(Request $request, string $slug, string $task, WorkspaceContext $context, TaskAccess $access, SaveTemplate $save, Templates $templates): JsonResponse
    {
        if ($access->roleForId($context, $task) === null) {
            throw new ResourceNotFound;
        }
        $template = $save->task($context, $task, $request->validate(TemplateRequest::save(project: false)));

        return new JsonResponse(['data' => $templates->present($context, $template)], 201);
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

    public function update(TemplateRequest $request, string $slug, string $template, WorkspaceContext $context, ManageTemplates $manage, Templates $templates): JsonResponse
    {
        return new JsonResponse(['data' => $templates->present($context, $manage->update($context, $template, $request->validated()))]);
    }

    /** M6.10 (Figma 156:26037): "Duplicate" in the manager's ··· — a copy, under the given name. */
    public function duplicate(Request $request, string $slug, string $template, WorkspaceContext $context, ManageTemplates $manage, Templates $templates): JsonResponse
    {
        $templates->find($context, $template); // an invisible one is 404 before any validation
        $copy = $manage->duplicate($context, $template, (string) $request->validate(TemplateRequest::duplicateTemplate())['name']);

        return new JsonResponse(['data' => $templates->present($context, $copy)], 201);
    }

    /** M6.10 extra 5: "Edit content" — a task template as a draft task. */
    public function content(string $slug, string $template, WorkspaceContext $context, ManageTemplates $manage): JsonResponse
    {
        // M7.2 (b): a doc template's title and body (the picker's preview); a task template's content.
        return new JsonResponse(['data' => $manage->contentFor($context, $template)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function updateContent(Request $request, string $slug, string $template, WorkspaceContext $context, ManageTemplates $manage, Templates $templates): JsonResponse
    {
        $templates->find($context, $template, 'task');
        /** @var array{title: string, description?: array<string, mixed>|null, subtasks: list<array{title: string}>, due?: int|null} $input */
        $input = $request->validate(TemplateRequest::content());

        return new JsonResponse(['data' => $templates->present($context, $manage->updateContent($context, $template, $input))]);
    }

    /** M6.10 extra 3 (Figma 156:26171): "Duplicate project…". */
    public function duplicateProject(Request $request, string $slug, string $project, WorkspaceContext $context, ProjectAccess $access, DuplicateProject $duplicate): JsonResponse
    {
        if ($access->roleFor($context, $project, ignoreArchive: true) === null) {
            throw new ResourceNotFound;
        }
        /** @var array{name: string, start_on?: string|null, include?: array<string, bool>} $input */
        $input = $request->validate(TemplateRequest::duplicateProject());
        [$copy, $undo] = $duplicate->handle($context, $project, $input, app()->getLocale());

        return new JsonResponse([
            'data' => (new ProjectResource($copy, $access->roleFor($context, $copy->id)))->resolve($request),
            'undo_token' => $undo->token,
            'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM),
        ], 201);
    }

    public function destroy(string $slug, string $template, WorkspaceContext $context, ManageTemplates $manage): JsonResponse
    {
        $undo = $manage->delete($context, $template);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}

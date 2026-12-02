<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Actions\BulkTasks;
use App\Modules\Tasks\Application\Actions\CreateTask;
use App\Modules\Tasks\Application\Actions\DeleteTask;
use App\Modules\Tasks\Application\Actions\ManageDependencies;
use App\Modules\Tasks\Application\Actions\PlaceTask;
use App\Modules\Tasks\Application\Actions\RestoreTask;
use App\Modules\Tasks\Application\Actions\UpdateTask;
use App\Modules\Tasks\Application\Queries\Subtasks;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskList;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Http\Requests\BulkTaskRequest;
use App\Modules\Tasks\Http\Requests\ListTasksRequest;
use App\Modules\Tasks\Http\Requests\PlaceTaskRequest;
use App\Modules\Tasks\Http\Requests\SetAssigneesRequest;
use App\Modules\Tasks\Http\Requests\TaskRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TaskController
{
    public function __construct(
        private readonly TaskAccess $access,
        private readonly TaskView $view,
    ) {}

    /** M7.6: the workspace's tasks the caller may see, filtered, cursor-paginated (session or API key). */
    public function index(ListTasksRequest $request, WorkspaceContext $context, TaskList $list): JsonResponse
    {
        return new JsonResponse($list->handle($context, $request->filters(), $request->limit()));
    }

    public function store(TaskRequest $request, WorkspaceContext $context, CreateTask $create): JsonResponse
    {
        return $this->respond($context, $create->handle($context, $request->taskData()), 201);
    }

    public function bulk(BulkTaskRequest $request, WorkspaceContext $context, BulkTasks $bulk): JsonResponse
    {
        /** @var list<string> $ids */
        $ids = $request->validated('task_ids');
        $result = $bulk->handle($context, (string) $request->validated('action'), $ids, $request->value());

        return new JsonResponse([
            'data' => ['count' => $result['count']],
            'undo_token' => $result['undo']->token,
            'undo_expires_at' => $result['undo']->expiresAt->format(DATE_ATOM),
        ]);
    }

    public function show(string $slug, string $task, WorkspaceContext $context): JsonResponse
    {
        $model = Task::query()->find($task);
        if ($model === null) {
            throw new ResourceNotFound;
        }

        return $this->respond($context, $model);
    }

    public function update(TaskRequest $request, string $slug, string $task, WorkspaceContext $context, UpdateTask $update): JsonResponse
    {
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        $changes = $request->taskData();
        // M7.10 (ADR-0024, as ADR-0018): the description's own version, optional for /v1 callers —
        // sent and stale: 409; not sent: the write goes through on If-Match alone, as before.
        $header = $request->header('If-Match-Description');
        $descriptionVersion = array_key_exists('description', $changes) && $header !== null ? IfMatchRequired::descriptionVersionFrom($header) : null;
        try {
            return $this->respond($context, $update->handle($context, $task, $version, $changes, $descriptionVersion));
        } catch (InvalidRichText $e) {
            throw $e->toValidation('description');
        }
    }

    /**
     * M7.2a (ADR-0027): PUT …/tasks/{task}/assignees — the whole ordered list (the first is the
     * primary). If-Match is required (rule 7); a stale version is 409 with the current task.
     */
    public function setAssignees(SetAssigneesRequest $request, string $slug, string $task, WorkspaceContext $context, UpdateTask $update): JsonResponse
    {
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));

        return $this->respond($context, $update->handle($context, $task, $version, ['assignees' => $request->assignees()]));
    }

    public function destroy(string $slug, string $task, WorkspaceContext $context, DeleteTask $delete): JsonResponse
    {
        $undo = $delete->handle($context, $task);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }

    public function restore(string $slug, string $task, WorkspaceContext $context, RestoreTask $restore): JsonResponse
    {
        return $this->respond($context, $restore->handle($context, $task));
    }

    public function move(PlaceTaskRequest $request, string $slug, string $task, WorkspaceContext $context, PlaceTask $place): JsonResponse
    {
        /** @var array{project_id?: string|null, section_id?: string|null, after_id?: string|null, before_id?: string|null} $to */
        $to = $request->validated();

        return $this->respond($context, $place->move($context, $task, $to));
    }

    public function addProject(PlaceTaskRequest $request, string $slug, string $task, WorkspaceContext $context, PlaceTask $place): JsonResponse
    {
        $model = $place->addToProject($context, $task, (string) $request->validated('project_id'), $request->validated('section_id'));

        return $this->respond($context, $model);
    }

    public function removeProject(string $slug, string $task, string $project, WorkspaceContext $context, PlaceTask $place): JsonResponse
    {
        [$model, $undo] = $place->removeFromProject($context, $task, $project);
        $response = $this->respond($context, $model);
        $response->setData([...(array) $response->getData(true), 'undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);

        return $response;
    }

    public function subtasks(Request $request, string $slug, string $task, WorkspaceContext $context, Subtasks $subtasks): JsonResponse
    {
        $page = $subtasks->handle($context, $task, $request->query('cursor') !== null ? (string) $request->query('cursor') : null);
        Task::loadAssignees($page['tasks']);

        return new JsonResponse([
            'data' => array_map(fn (Task $t): array => TaskView::fields($t), $page['tasks']),
            'next_cursor' => $page['next_cursor'],
        ]);
    }

    /** The tasks this one waits on (spec 8.1). */
    public function dependencies(string $slug, string $task, WorkspaceContext $context, ManageDependencies $dependencies): JsonResponse
    {
        return new JsonResponse(['data' => $dependencies->of($context, $task)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function setDependencies(Request $request, string $slug, string $task, WorkspaceContext $context, ManageDependencies $dependencies): JsonResponse
    {
        // Visibility first: for a task one cannot see every answer is 404, never 422.
        if ($this->access->roleForId($context, $task) === null) {
            throw new ResourceNotFound;
        }
        $input = $request->validate(['blocker_ids' => ['present', 'array', 'max:'.ManageDependencies::MAX], 'blocker_ids.*' => ['string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/']]);

        return new JsonResponse(['data' => $dependencies->set($context, $task, array_values($input['blocker_ids']))]);
    }

    private function respond(WorkspaceContext $context, Task $task, int $status = 200): JsonResponse
    {
        $role = $this->access->roleFor($context, $task);
        if ($role === null) {
            throw new ResourceNotFound;
        }

        return new JsonResponse(['data' => $this->view->of($task, $role, $context)], $status, ['ETag' => '"'.$task->version.'"']);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Actions\AskApprovalAgain;
use App\Modules\Tasks\Application\Actions\ConvertTask;
use App\Modules\Tasks\Application\Actions\CreateFollowUp;
use App\Modules\Tasks\Application\Actions\DecideApproval;
use App\Modules\Tasks\Application\Actions\DuplicateTask;
use App\Modules\Tasks\Application\Actions\ManageReminders;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Http\Requests\TaskLevelRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;

/** M6.2 part A (spec 23.2): convert, approval decision, duplicate, follow-up, reminders. */
final class TaskLevelController
{
    public function __construct(
        private readonly TaskAccess $access,
        private readonly TaskView $view,
    ) {}

    public function convert(TaskLevelRequest $request, string $slug, string $task, WorkspaceContext $context, ConvertTask $convert): JsonResponse
    {
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        $data = $request->levelData();
        [$model, $undo] = $convert->handle($context, $task, $version, (string) $data['to'], isset($data['parent_id']) ? (string) $data['parent_id'] : null);

        return $this->respond($context, $model, 200, $undo);
    }

    public function approval(TaskLevelRequest $request, string $slug, string $task, WorkspaceContext $context, DecideApproval $decide): JsonResponse
    {
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        $data = $request->levelData();

        [$model, $undo] = $decide->handle($context, $task, $version, (string) $data['decision'], isset($data['comment']) ? (string) $data['comment'] : null);

        return $this->respond($context, $model, 200, $undo);
    }

    /** M6.10 (Figma 153:25790): the requester asks for the decision again. */
    public function askAgain(TaskLevelRequest $request, string $slug, string $task, WorkspaceContext $context, AskApprovalAgain $ask): JsonResponse
    {
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));

        return $this->respond($context, $ask->handle($context, $task, $version));
    }

    public function duplicate(TaskLevelRequest $request, string $slug, string $task, WorkspaceContext $context, DuplicateTask $duplicate): JsonResponse
    {
        $data = $request->levelData();
        /** @var array<string, bool> $include */
        $include = array_map('boolval', (array) ($data['include'] ?? []));
        [$model, $undo] = $duplicate->handle($context, $task, (string) $data['title'], $include);

        return $this->respond($context, $model, 201, $undo);
    }

    public function followUp(TaskLevelRequest $request, string $slug, string $task, WorkspaceContext $context, CreateFollowUp $followUp): JsonResponse
    {
        /** @var array{title: string, assignee_sub?: string|null, due_on?: string|null, due_at?: mixed, project_id?: string|null, section_id?: string|null, complete_original?: bool} $data */
        $data = $request->levelData();

        return $this->respond($context, $followUp->handle($context, $task, $data, $request->header('If-Match')), 201);
    }

    public function reminders(string $slug, string $task, WorkspaceContext $context, ManageReminders $reminders): JsonResponse
    {
        return new JsonResponse(['data' => $reminders->list($context, $task)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function remind(TaskLevelRequest $request, string $slug, string $task, WorkspaceContext $context, ManageReminders $reminders): JsonResponse
    {
        return new JsonResponse(['data' => $reminders->create($context, $task, $request->levelData()['remind_at'])], 201);
    }

    public function updateReminder(TaskLevelRequest $request, string $slug, string $task, string $reminder, WorkspaceContext $context, ManageReminders $reminders): JsonResponse
    {
        /** @var array{state?: string, remind_at?: \DateTimeInterface} $changes */
        $changes = $request->levelData();

        return new JsonResponse(['data' => $reminders->update($context, $task, $reminder, $changes)]);
    }

    public function deleteReminder(string $slug, string $task, string $reminder, WorkspaceContext $context, ManageReminders $reminders): JsonResponse
    {
        $undo = $reminders->delete($context, $task, $reminder);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }

    private function respond(WorkspaceContext $context, Task $task, int $status = 200, ?IssuedUndo $undo = null): JsonResponse
    {
        $role = $this->access->roleFor($context, $task->refresh());
        if ($role === null) {
            throw new ResourceNotFound;
        }
        $body = ['data' => $this->view->of($task, $role, $context)];
        if ($undo !== null) {
            $body += ['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)];
        }

        return new JsonResponse($body, $status, ['ETag' => '"'.$task->version.'"']);
    }
}

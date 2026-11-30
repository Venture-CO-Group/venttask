<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * spec 23.2 T1 (Figma 139:19635): a follow-up — a new task linked to the one it follows up
 * ("Follow-up of …" on the new one, "Follow-up created: …" on the original), in the same project
 * unless another is chosen; its assignee and due date are the user's choice. Optionally the
 * original is completed in the same step (with its If-Match, rule 7).
 */
final class CreateFollowUp
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly CreateTask $create,
        private readonly UpdateTask $update,
        private readonly TaskView $view,
        private readonly ProjectAccess $projects,
    ) {}

    /**
     * @param  array{title: string, assignee_sub?: string|null, due_on?: string|null, due_at?: mixed, project_id?: string|null, section_id?: string|null, complete_original?: bool}  $data
     */
    public function handle(WorkspaceContext $context, string $taskId, array $data, ?string $ifMatch): Task
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $data, $ifMatch): Task {
            [$original, $role] = $this->writes->find($context, $taskId);
            $complete = (bool) ($data['complete_original'] ?? false);
            if ($complete) {
                $version = IfMatchRequired::versionFrom($ifMatch);
                if (! TaskAccess::canComplete($role, $original, $context)) {
                    throw new Forbidden;
                }
                if ($original->version !== $version) {
                    throw new VersionConflict($this->view->of($original, $role, $context), $original->version);
                }
            }

            $projectId = array_key_exists('project_id', $data) ? $data['project_id'] : $this->defaultProject($context, $original);
            $sectionId = $data['section_id'] ?? null;
            if (! array_key_exists('section_id', $data) && $projectId !== null) {
                $sectionId = ProjectTask::query()->where('task_id', $original->root_id)->where('project_id', $projectId)->value('section_id');
            }
            $followUp = $this->create->handle($context, [
                'title' => $data['title'],
                'project_id' => $projectId,
                'section_id' => $projectId === null ? null : $sectionId,
                'assignee_sub' => $data['assignee_sub'] ?? null,
                'due_on' => $data['due_on'] ?? null,
                'due_at' => $data['due_at'] ?? null,
                'follow_up_of' => $original->id,
            ]);
            $this->writes->record($context, 'follow_up_of', $followUp->id, null, ['follow_up_of' => $original->id]);
            $this->writes->record($context, 'follow_up_created', $original->id, null, ['follow_up' => $followUp->id]);
            if ($complete && $original->completed_at === null) {
                $this->update->handle($context, $original->id, $original->version, ['completed' => true]);
            }

            return $followUp;
        });
    }

    /**
     * The original's first project this user may add tasks to (a subtask: its root's); a private
     * original's follow-up is private too. Only able to read its projects: 403.
     */
    private function defaultProject(WorkspaceContext $context, Task $original): ?string
    {
        $projects = $this->create->projectsOfRoot($original->root_id);
        foreach ($projects as $projectId) {
            if ($this->projects->roleFor($context, $projectId)?->canEditTasks() ?? false) {
                return $projectId;
            }
        }
        if ($projects !== []) {
            throw new Forbidden;
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Fields\Domain\Contracts\WorkspaceCopies;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\MentionRelabel;
use App\Modules\Platform\Domain\RequestId;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Tasks\Application\Jobs\RecordCopiedOut;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskIds;
use App\Modules\Tasks\Domain\CopyRefused;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\TaskCopy;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tasks\Domain\TaskType;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * M7.13 (ADR-0026): a task copied into another workspace of the same person. The only action that
 * touches two workspaces on purpose, so it never holds both in one transaction:
 *
 *  1. read, in the source's scope: the task (visible to the person, rule 2; not by a workspace
 *     guest) and what was chosen, into a TaskCopy — no source id travels in it;
 *  2. write, in its own transaction in the target's scope (membership computed by the server, else
 *     404): the copy, with the existing CreateTask writer; its Undo lives there (rule 4);
 *  3. one audit row in the source's scope: `task.copied_out`, without naming the target
 *     (owner decision 2026-12-02) — only after the copy exists.
 *
 * What comes: title, type, priority; by option the description (mentions and task links as plain
 * text), subtasks, start / due dates, labels (by name, created if the person may), custom-field
 * values (by name and type). Assignees stay only if they may be assigned there. Never: files,
 * comments, time, followers, dependencies, an approval's decision (H51 (1)).
 */
final class CopyTaskToWorkspace
{
    public const OPTIONS = ['subtasks', 'description', 'labels', 'custom_fields', 'due_dates'];

    /** Who may create a label in the target (ManageLabels: owners, admins, members — an allowlist). */
    private const LABEL_MAKERS = ['owner', 'admin', 'member'];

    private int $read = 0;

    /** @var array{labels: list<string>, fields: list<string>, assignees: int} */
    private array $skipped = ['labels' => [], 'fields' => [], 'assignees' => 0];

    public function __construct(
        private readonly WorkspaceScope $scope,
        private readonly AsMember $asMember,
        private readonly TaskAccess $access,
        private readonly TaskIds $taskIds,
        private readonly CreateTask $create,
        private readonly TaskAssignees $assignees,
        private readonly ProjectAccess $projects,
        private readonly ProjectNames $names,
        private readonly MembershipRole $members,
        private readonly WorkspaceSummary $workspaces,
        private readonly WorkspaceCopies $extras,
        private readonly ActivityLog $activities,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
        private readonly RequestId $requestId,
    ) {}

    /** Phase 0, for the request's validation: does the person see this task in the source (else 404)? */
    public function visible(WorkspaceContext $source, string $taskId): bool
    {
        return $this->scope->run($source, fn (): bool => $this->access->roleForId($source, $taskId) !== null);
    }

    /**
     * @param  array<string, bool>  $options  self::OPTIONS → chosen (missing = no)
     * @return array{data: array<string, mixed>, skipped: array{labels: list<string>, fields: list<string>, assignees: int}, undo_token: string, undo_expires_at: string}
     */
    public function handle(WorkspaceContext $source, string $taskId, string $workspaceId, ?string $projectId, ?string $sectionId, array $options): array
    {
        $this->read = 0;
        $this->skipped = ['labels' => [], 'fields' => [], 'assignees' => 0];

        // 1. Read in the source's scope (its own transaction; nothing is written there).
        $copy = $this->scope->run($source, function () use ($source, $taskId, $options): TaskCopy {
            $task = Task::query()->whereKey($taskId)->first();
            if ($task === null || $this->access->roleFor($source, $task) === null) {
                throw new ResourceNotFound;
            }
            if ($source->role === 'guest') {
                throw CopyRefused::guest();
            }

            return $this->snapshot($source, $task, $options);
        });

        if (strtoupper($workspaceId) === $source->workspaceId) {
            throw CopyRefused::sameWorkspace();
        }

        // 2. Write in the target's scope, in a transaction of its own. The target is one of the
        // person's own workspaces, the membership computed by the server (Tenancy) — else 404.
        $result = $this->asMember->run($source->sub, $workspaceId, fn (WorkspaceContext $target): array => $this->write($target, $copy, $projectId, $sectionId))
            ?? throw new ResourceNotFound;

        // 3. The source's audit trail: data left, not where to. Under a request id of its own, so the
        // two workspaces' audit rows cannot be joined on it (security review S5).
        $after = ['tasks' => $copy->count(), 'options' => array_values(array_filter(self::OPTIONS, fn (string $o): bool => $options[$o] ?? false))];
        $requestId = $this->requestId->current();
        $this->requestId->set((string) Str::uuid());
        try {
            $this->scope->run($source, fn () => $this->audit->record('task.copied_out', $source->workspaceId, 'task', $taskId, null, $after, $source->sub));
        } catch (Throwable $e) {
            // The copy exists (and is undoable there): the client must not copy again. The row is the
            // source admin's only trace, so it is retried from the queue until it is written.
            Log::error('copy_to_workspace.audit_failed', ['workspace_id' => $source->workspaceId, 'task_id' => $taskId, 'event' => 'task.copied_out', 'error' => $e::class]);
            RecordCopiedOut::dispatch($source->sub, (string) $source->workspaceId, (string) $source->role, $taskId, $after);
        } finally {
            $this->requestId->set($requestId);
        }

        return [...$result, 'skipped' => $this->skipped];
    }

    /** This app's own host: a link to it names a workspace (its slug) and a task (its id). */
    private function appHost(): string
    {
        return (string) parse_url((string) config('app.url'), PHP_URL_HOST);
    }

    /** @param  array<string, bool>  $options */
    private function snapshot(WorkspaceContext $source, Task $task, array $options): TaskCopy
    {
        if (++$this->read > DuplicateTask::MAX_TASKS) {
            throw TaskRules::copyTooLarge();
        }
        $dates = $options['due_dates'] ?? false;
        $extras = ($options['labels'] ?? false) || ($options['custom_fields'] ?? false) ? $this->extras->read($task->id, $this->projects->visibleIds($source, $this->taskIds->projectsOf($task->id))) : ['labels' => [], 'fields' => []];
        $subtasks = [];
        if ($options['subtasks'] ?? false) {
            foreach (Task::query()->where('parent_id', $task->id)->orderBy('position')->orderBy('id')->get() as $sub) {
                $subtasks[] = $this->snapshot($source, $sub, $options);
            }
        }

        return new TaskCopy(
            title: $task->title,
            type: in_array($task->type, TaskType::TYPES, true) ? $task->type : 'task',
            priority: (string) $task->priority,
            // Task links point into the source: they become "#" before anything leaves.
            description: ($options['description'] ?? false) && is_array($task->description) ? MentionRelabel::toPlainText($task->description, null, $this->appHost()) : null,
            startOn: $dates ? $task->start_on?->format('Y-m-d') : null,
            dueOn: $dates ? $task->due_on?->format('Y-m-d') : null,
            dueAt: $dates ? $task->due_at?->toIso8601ZuluString() : null,
            assignees: $task->assignees(),
            extras: [
                'labels' => ($options['labels'] ?? false) ? $extras['labels'] : [],
                'fields' => ($options['custom_fields'] ?? false) ? $extras['fields'] : [],
            ],
            subtasks: $subtasks,
        );
    }

    /** @return array{data: array<string, mixed>, undo_token: string, undo_expires_at: string} */
    private function write(WorkspaceContext $target, TaskCopy $copy, ?string $projectId, ?string $sectionId): array
    {
        if ($projectId !== null) {
            $role = $this->projects->roleFor($target, $projectId);
            if ($role === null) {
                throw new ResourceNotFound;
            }
            if (! $role->canEditTasks()) {
                throw CopyRefused::projectReadOnly();
            }
            $sectionId = $this->create->sectionIn($target, $projectId, $sectionId);
        } elseif ($sectionId !== null) {
            throw new ResourceNotFound; // a section without its project is nowhere
        }

        $place = $projectId === null ? [] : ['project_id' => $projectId, 'section_id' => $sectionId];
        $root = $this->place($target, $copy, $place, $projectId === null ? [] : [$projectId], $projectId);
        $this->activities->record($target, $root->id, 'copied_in', null, null);
        $this->audit->record('task.copied_in', $target->workspaceId, 'task', $root->id, null, ['tasks' => $copy->count()], $target->sub);
        $root->refresh();
        $undo = $this->undo->issue(UndoDuplicateTask::class, ['task_id' => $root->id, 'version_after' => $root->version]);

        $workspace = $this->workspaces->handle($target);
        $names = $this->names->of($projectId === null ? [] : [$projectId], $sectionId === null ? [] : [$sectionId]);

        return [
            'data' => [
                'id' => $root->id,
                'workspace' => ['id' => (string) $target->workspaceId, 'slug' => (string) ($workspace['slug'] ?? ''), 'name' => (string) ($workspace['name'] ?? '')],
                'project' => $projectId === null ? null : ['id' => $projectId, 'name' => $names['projects'][$projectId]['name'] ?? ''],
                'section' => $sectionId === null ? null : ['id' => $sectionId, 'name' => $names['sections'][$sectionId] ?? ''],
                'tasks' => $copy->count(),
            ],
            'undo_token' => $undo->token,
            'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM),
        ];
    }

    /**
     * @param  array<string, mixed>  $place  project_id + section_id, or parent_id, or nothing (private)
     * @param  list<string>  $projectIds  the copy's projects (for who may be assigned and the fields)
     */
    private function place(WorkspaceContext $target, TaskCopy $copy, array $place, array $projectIds, ?string $projectId): Task
    {
        $assignees = $this->assignees->assignable($target, $copy->assignees, $projectIds);
        $this->skipped['assignees'] += count($copy->assignees) - count($assignees);

        $task = $this->create->handle($target, [
            ...$place,
            'title' => $copy->title,
            'type' => $copy->type,
            'priority' => $copy->priority,
            'assignees' => $assignees,
            'start_on' => $copy->startOn,
            'due_on' => $copy->dueOn,
            'due_at' => $copy->dueAt,
        ]);
        if ($copy->description !== null) {
            $words = MentionRelabel::toPlainText($copy->description, fn (string $sub): bool => $this->members->of($sub, (string) $target->workspaceId) !== null, $this->appHost());
            $clean = RichText::clean($words, [], true, $target->workspaceId);
            if ($clean->text !== '') {
                $task->description = $clean->document;
                $task->description_text = $clean->text;
                $task->save();
            }
        }
        if ($copy->extras['labels'] !== [] || $copy->extras['fields'] !== []) {
            $left = $this->extras->write($target, $task->id, $projectId, $copy->extras, in_array($target->role, self::LABEL_MAKERS, true),
                fn (string $sub): bool => $this->assignees->assignable($target, [$sub], $projectIds) !== []);
            $this->skipped['labels'] = array_values(array_unique([...$this->skipped['labels'], ...$left['labels']]));
            $this->skipped['fields'] = array_values(array_unique([...$this->skipped['fields'], ...$left['fields']]));
        }
        foreach ($copy->subtasks as $sub) {
            $this->place($target, $sub, ['parent_id' => $task->id], $projectIds, $projectId);
        }

        return $task;
    }
}

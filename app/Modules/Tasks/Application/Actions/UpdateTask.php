<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Files\Application\Queries\CoverImages;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskDates;
use App\Modules\Tasks\Application\Queries\TaskView;
use App\Modules\Tasks\Domain\Contracts\TaskLinks;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\Recurrence;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Changes a task's fields with If-Match (rule 7): a stale version gets 409 with the current task. */
final class UpdateTask
{
    // assignee_sub is not filled here: the list and its mirror are written by TaskAssignees (ADR-0027).
    private const FIELDS = ['title', 'priority', 'start_on', 'due_on', 'due_at', 'estimate_minutes'];

    public function __construct(
        private readonly TaskWrites $writes,
        private readonly TaskView $view,
        private readonly CreateTask $create,
        private readonly SpawnNextOccurrence $recur,
        private readonly TaskDates $dates,
        private readonly CoverImages $covers,
        private readonly TaskLinks $links,
        private readonly TaskAssignees $assignees,
    ) {}

    /**
     * @param  array<string, mixed>  $changes  validated UpdateTaskRequest; `assignees` (the whole ordered
     *                                         list, M7.2a PUT …/assignees) or `assignee_sub` (the primary only)
     * @param  int|null  $expectedDescriptionVersion  If-Match-Description (M7.10): the description's own
     *                                                version; optional (null: not checked — /v1 callers
     *                                                without it, internal callers)
     */
    public function handle(WorkspaceContext $context, string $taskId, int $expectedVersion, array $changes, ?int $expectedDescriptionVersion = null): Task
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $expectedVersion, $changes, $expectedDescriptionVersion): Task {
            [$task, $role] = $this->writes->find($context, $taskId);

            // Only completing / reopening: a commenter may do that on a task assigned to them.
            $onlyCompletion = array_keys($changes) === ['completed'];
            if ($onlyCompletion ? ! TaskAccess::canComplete($role, $task, $context) : ! $role->canEditTasks()) {
                throw new Forbidden;
            }
            if ($task->version !== $expectedVersion) {
                throw new VersionConflict($this->view->of($task, $role, $context), $task->version);
            }
            // Shared editing saves the description without moving the task's version: a description
            // edit checks the description's own version too, when the caller sent it (ADR-0024).
            if (array_key_exists('description', $changes) && $expectedDescriptionVersion !== null && $task->description_version !== $expectedDescriptionVersion) {
                throw new VersionConflict($this->view->of($task, $role, $context), $task->version);
            }
            // ADR-0027: the whole list, or the old /v1 write that replaces only the primary.
            $assignees = match (true) {
                array_key_exists('assignees', $changes) => array_values(array_map('strval', (array) $changes['assignees'])),
                array_key_exists('assignee_sub', $changes) => TaskAssignees::withPrimary($task->assignees(), $changes['assignee_sub'] === null ? null : (string) $changes['assignee_sub']),
                default => null,
            };
            if ($assignees !== null) {
                if (count(array_unique($assignees)) > TaskAssignees::MAX) {
                    throw TaskRules::tooManyAssignees();
                }
                // Only who is new is checked: someone already on it stays when the list is reordered.
                $this->assignees->check($context, array_values(array_diff($assignees, $task->assignees())), $this->create->projectsOfRoot($task->root_id));
            }

            $before = TaskView::fields($task);
            $task->fill(array_intersect_key($changes, array_flip(self::FIELDS)));
            if ($assignees !== null) {
                $this->assignees->put($task, $assignees);
            }
            $describe = array_key_exists('description', $changes);
            if ($describe) {
                // Allowlisted Tiptap JSON (RichText); an empty description is no description.
                $clean = is_array($changes['description']) ? RichText::clean($changes['description'], null, true, $context->workspaceId) : null;
                if ($clean !== null && $clean->text === '' && $clean->mentions === [] && $clean->taskRefs === []) {
                    $clean = null;
                }
                // T9: the tasks it links hear of it once ("Mentioned in …").
                $this->links->note($context, $task->id, $clean->taskRefs ?? []);
                if (! CheckpointDescription::sameDescription($this->writes->db, $task->id, $clean?->document)) {
                    $task->description_version++; // (the tasks trigger would too; here the answer shows it)
                }
                $task->description = $clean?->document;
                $task->description_text = $clean?->text;
            }
            // One kind of due date at a time: setting one clears the other.
            if (array_key_exists('due_on', $changes) && $changes['due_on'] !== null) {
                $task->due_at = null;
            }
            if (array_key_exists('due_at', $changes) && $changes['due_at'] !== null) {
                $task->due_on = null;
            }
            $this->checkRange($context, $task, array_key_exists('start_on', $changes));
            if (array_key_exists('cover_file_id', $changes)) {
                // T7 / rule 9: only a clean image of this very task (its thumbnail is what shows).
                $cover = $changes['cover_file_id'];
                if ($cover !== null && ! $this->covers->allowed($task->id, (string) $cover)) {
                    throw TaskRules::coverNotAllowed();
                }
                $task->cover_file_id = $cover === null ? null : (string) $cover;
            }
            $completedNow = false;
            if (array_key_exists('recurrence', $changes)) {
                $task->recurrence = $this->recurrenceOf($task, $changes['recurrence']);
            }
            if (array_key_exists('completed', $changes)) {
                $done = (bool) $changes['completed'];
                if ($done && $task->completed_at === null) {
                    $completedNow = true;
                    $task->completed_at = now();
                    $task->completed_by = $context->sub;
                } elseif (! $done) {
                    $task->completed_at = null;
                    $task->completed_by = null;
                }
            }
            $task->version++;
            $task->save();

            $after = TaskView::fields($task);
            $changed = array_diff(array_keys(array_diff_assoc(array_map('json_encode', $after), array_map('json_encode', $before))), ['version', 'updated_at']);
            $beforeLine = array_intersect_key($before, array_flip($changed));
            $afterLine = array_intersect_key($after, array_flip($changed));
            if ($describe) {
                // The timeline says the description changed; its content stays out of audit and activity.
                $beforeLine['description'] = true;
                $afterLine['description'] = true;
            }
            $this->writes->record($context, 'updated', $task->id, $beforeLine, $afterLine);
            if ($completedNow) {
                $this->recur->handle($context, $task); // spec 8.4: the next instance, once per occurrence
            }

            return $task;
        });
    }

    /**
     * T4: start_on <= the due day. A start the user set is refused when it is after the due date;
     * a due date moved before an earlier start takes the start away (the range is gone, not reversed).
     */
    private function checkRange(WorkspaceContext $context, Task $task, bool $startGiven): void
    {
        $start = $task->start_on?->format('Y-m-d');
        $due = $this->dates->dueDay($context->sub, $task->due_on?->format('Y-m-d'), $task->due_at);
        if ($start === null || $due === null || $start <= $due) {
            return;
        }
        if ($startGiven) {
            throw TaskRules::startAfterDue();
        }
        $task->start_on = null;
    }

    /** The rule in its canonical form, or null ("does not repeat"); only a top-level task repeats. */
    private function recurrenceOf(Task $task, mixed $rule): ?string
    {
        if ($rule === null || $rule === '') {
            return null;
        }
        try {
            if (! is_string($rule) || $task->parent_id !== null) {
                throw new InvalidArgumentException;
            }

            return Recurrence::parse($rule)->toString();
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['recurrence' => 'errors.recurrence_invalid']);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Application\Support\Positions;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Tasks\Application\Queries\UserClock;
use App\Modules\Tasks\Domain\Models\ProjectTask;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Domain\Recurrence;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * spec 8.4: completing a repeating task creates its next instance — then, not ahead of time —
 * with the new due date, the description and the (open again) subtasks; no comments, no files.
 * Once per occurrence: recur:{task_id}:{occurrence_date} is claimed first, so a double click, a
 * retried request, or completing the same task again after reopening creates nothing more.
 * Called inside the transaction of the completion.
 */
final class SpawnNextOccurrence
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly ProjectSections $sections,
        private readonly UserClock $clock,
        private readonly TaskAssignees $assignees,
    ) {}

    public function handle(WorkspaceContext $context, Task $task): ?Task
    {
        if ($task->recurrence === null || $task->parent_id !== null) {
            return null;
        }
        try {
            $rule = Recurrence::parse((string) $task->recurrence);
        } catch (InvalidArgumentException) {
            return null; // a rule we no longer understand never blocks completing the task
        }
        $db = $this->writes->db;
        // The person's own calendar: a timed due date falls on the day — and at the wall-clock time —
        // it has where they are (Friday 19:00 in Mexico City is Friday there, though Saturday in UTC),
        // and the next one keeps that local time across a daylight-saving change.
        $zone = $this->clock->timeZone($context->sub);
        $localDue = $task->due_at === null ? null : (new DateTimeImmutable($task->due_at->utc()->format('Y-m-d H:i:s'), new DateTimeZone('UTC')))->setTimezone($zone);
        $base = new DateTimeImmutable($task->due_on?->format('Y-m-d') ?? $localDue?->format('Y-m-d') ?? (new DateTimeImmutable('now', $zone))->format('Y-m-d'));
        $claimed = $db->affectingStatement(
            'insert into task_recurrences (id, workspace_id, task_id, occurrence_on, dedupe_key, created_at) values (?, ?, ?, ?, ?, now()) on conflict (dedupe_key) do nothing',
            [(string) Str::ulid(), $context->workspaceId, $task->id, $base->format('Y-m-d'), "recur:{$task->id}:{$base->format('Y-m-d')}"],
        );
        if ($claimed === 0) {
            return null;
        }
        $next = $rule->after($base);
        $days = (int) $base->diff($next)->days;

        $id = (string) Str::ulid();
        $this->writes->lockList('private:'.$task->created_by);
        $copy = Task::query()->create([
            'id' => $id, 'workspace_id' => $context->workspaceId, 'parent_id' => null, 'root_id' => $id,
            'title' => $task->title, 'assignee_sub' => $task->assignee_sub, 'priority' => $task->priority,
            'description' => $task->description, 'description_text' => $task->description_text, 'recurrence' => $task->recurrence,
            'start_on' => $task->start_on?->addDays($days)->format('Y-m-d'),
            'due_on' => $task->due_at === null ? $next->format('Y-m-d') : null,
            'due_at' => $localDue === null ? null : (new DateTimeImmutable($next->format('Y-m-d').' '.$localDue->format('H:i:s'), $zone))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
            'position' => Positions::place($db->table('tasks')->whereNull('parent_id')->where('created_by', $task->created_by), null, null),
            'created_by' => $task->created_by, // a private task stays its creator's
        ]);

        // The same projects; out of a done column it starts again in the project's first open section.
        foreach (ProjectTask::query()->where('task_id', $task->id)->orderBy('created_at')->get() as $placement) {
            $sectionId = $placement->section_id;
            if ($sectionId !== null && ($this->sections->find((string) $sectionId)['is_done_column'] ?? false)) {
                $open = array_values(array_filter($this->sections->ofProject((string) $placement->project_id), fn (array $s): bool => ! $s['is_done_column']));
                $sectionId = $open[0]['id'] ?? null;
            }
            $this->writes->lockList('project:'.$placement->project_id);
            ProjectTask::query()->create([
                'workspace_id' => $context->workspaceId, 'project_id' => $placement->project_id, 'task_id' => $id, 'section_id' => $sectionId,
                'position' => Positions::place($db->table('project_tasks')->where('project_id', $placement->project_id)->where('section_id', $sectionId), null, null, 'task_id'),
            ]);
        }
        // Its subtasks, open again, in their order — each with the same assignees (ADR-0027).
        $lists = [$id => $task->assignees()];
        $subtasks = Task::query()->where('parent_id', $task->id)->orderBy('position')->get();
        Task::loadAssignees($subtasks);
        foreach ($subtasks as $sub) {
            $subId = (string) Str::ulid();
            Task::query()->create([
                'id' => $subId, 'workspace_id' => $context->workspaceId, 'parent_id' => $id, 'root_id' => $id,
                'title' => $sub->title, 'assignee_sub' => $sub->assignee_sub, 'priority' => $sub->priority, 'position' => $sub->position, 'created_by' => $sub->created_by,
            ]);
            $lists[$subId] = $sub->assignees();
        }
        $this->assignees->seed((string) $context->workspaceId, $lists);
        $copy->rememberAssignees($lists[$id]);
        $db->table('task_recurrences')->where('dedupe_key', "recur:{$task->id}:{$base->format('Y-m-d')}")->update(['next_task_id' => $id]);
        $this->writes->record($context, 'created', $id, null, ['title' => $copy->title, 'assignee_sub' => $copy->assignee_sub, 'assignees' => $lists[$id], 'recurred_from' => $task->id]);

        return $copy;
    }
}

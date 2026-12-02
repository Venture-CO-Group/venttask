<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Collaboration\Application\Queries\CommentCounts;
use App\Modules\Files\Application\Queries\CoverImages;
use App\Modules\Files\Application\Queries\FileCounts;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** The /v1 shape of a task — the API resource and the 409 `current` body share it. */
final class TaskView
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly ProjectNames $names,
        private readonly CommentCounts $comments,
        private readonly FileCounts $files,
        private readonly BlockedTasks $blocked,
        private readonly TaskAccess $tasks,
        private readonly CoverImages $covers,
    ) {}

    /**
     * One task with its subtask counter and the projects it is in — only those this user can see:
     * a private project's existence is not told to anyone outside it (ADR-0003).
     *
     * @return array<string, mixed>
     */
    public function of(Task $task, ?ProjectRole $role, WorkspaceContext $context): array
    {
        $counts = $this->db->selectOne(
            'select count(*) as total, count(completed_at) as done from tasks where parent_id = ? and deleted_at is null',
            [$task->id],
        );
        $placements = $this->db->table('project_tasks')->where('task_id', $task->id)
            ->orderBy('created_at')->orderBy('id')->get(['project_id', 'section_id', 'position'])->all();
        $visible = $this->access->rolesFor($context, array_map(fn (object $p): string => (string) $p->project_id, $placements));
        $shown = array_values(array_filter($placements, fn (object $p): bool => isset($visible[(string) $p->project_id])));
        $names = $this->names->of(
            array_map(fn (object $p): string => (string) $p->project_id, $shown),
            array_values(array_filter(array_map(fn (object $p): ?string => $p->section_id === null ? null : (string) $p->section_id, $shown))),
        );
        $projects = array_map(fn (object $p): array => [
            'project_id' => $p->project_id,
            'project_name' => $names['projects'][(string) $p->project_id]['name'] ?? '',
            'project_color' => $names['projects'][(string) $p->project_id]['color'] ?? null,
            'section_id' => $p->section_id,
            'section_name' => $p->section_id === null ? null : ($names['sections'][(string) $p->section_id] ?? null),
            'position' => $p->position,
        ], $shown);

        return [
            ...self::fields($task),
            'subtasks' => ['total' => (int) ($counts->total ?? 0), 'done' => (int) ($counts->done ?? 0)],
            'comments' => $this->comments->forTasks([$task->id])[$task->id] ?? 0,
            'files' => $this->files->forTasks([$task->id])[$task->id] ?? 0,
            'blocked' => isset($this->blocked->among([$task->id])[$task->id]),
            'following' => $this->db->table('task_followers')->where('task_id', $task->id)->where('sub', $context->sub)->exists(),
            'projects' => $projects,
            // T1: the task this one follows up — its title only for whoever may see it (rule 2).
            'follow_up' => $task->follow_up_of === null ? null : $this->followUp($context, $task->follow_up_of),
            // T8: my own reminders on it; nobody else's are ever shown.
            'reminders' => $this->reminders($context, $task->id),
            'cover' => $task->cover_file_id === null ? null : ($this->covers->forTasks([$task->id => $task->cover_file_id])[$task->id] ?? null),
            // Allowlisted Tiptap JSON (RichText); the client renders it node by node, never as HTML.
            'description' => $task->description,
            // M7.10 (ADR-0024): the description's own version — send it back in If-Match-Description.
            'description_version' => (int) ($task->description_version ?? 1),
            // M6.6 E3: the public-form response this task came from — who sent it, to reply to them.
            'submission' => $this->submission($context, $task->id),
            'role' => $role?->value,
        ];
    }

    /**
     * M6.10 (Figma 159:26464, dev note 4): "Source · Submitted via form · <form>". The form's id (the
     * link to it) only for who manages its project and only while it exists; a deleted form is its
     * name as plain text. The submitter's name and e-mail to members only — never to a guest.
     *
     * @return array{form: string, form_id: string|null, project_id: string, deleted: bool, reference: string, name: string|null, email: string|null, erased: bool, created_at: string}|null
     */
    private function submission(WorkspaceContext $context, string $taskId): ?array
    {
        $row = $this->db->table('form_submissions as s')->join('forms as f', 'f.id', '=', 's.form_id')->where('s.task_id', $taskId)
            ->first(['f.id as form_id', 'f.project_id', 'f.deleted_at', 'f.name as form', 's.reference', 's.submitter_name', 's.submitter_email', 's.created_at']);
        if ($row === null) {
            return null;
        }
        $projectId = trim((string) $row->project_id);
        $deleted = $row->deleted_at !== null;
        $manages = ! $deleted && ($this->access->rolesFor($context, [$projectId])[$projectId] ?? null)?->canManage() === true;
        $member = $context->role !== 'guest';

        return [
            'form' => (string) $row->form, 'form_id' => $manages ? trim((string) $row->form_id) : null,
            'project_id' => $projectId, 'deleted' => $deleted, 'reference' => (string) $row->reference,
            'name' => $member ? $row->submitter_name : null, 'email' => $member ? $row->submitter_email : null,
            // Cleared after the retention period (forms:prune) — said to members; a guest is told nothing.
            'erased' => $member && $row->submitter_email === null && $row->submitter_name === null,
            'created_at' => (new \DateTimeImmutable((string) $row->created_at))->format(DATE_ATOM),
        ];
    }

    /** @return array{id: string|null, title: string|null} */
    private function followUp(WorkspaceContext $context, string $id): array
    {
        $task = Task::query()->withTrashed()->find($id);
        if ($task === null || $task->deleted_at !== null || $this->tasks->roleFor($context, $task) === null) {
            return ['id' => null, 'title' => null]; // "a restricted task": neither its title nor that it exists
        }

        return ['id' => $task->id, 'title' => $task->title];
    }

    /** @return list<array{id: string, remind_at: string, state: string, auto: bool}> */
    private function reminders(WorkspaceContext $context, string $taskId): array
    {
        return array_map(fn (object $r): array => TaskReminderView::of($r), $this->db->table('task_reminders')->where('task_id', $taskId)->where('sub', $context->sub)
            ->where('state', 'pending')->orderBy('remind_at')->limit(20)->get()->all());
    }

    /** @return array<string, mixed> */
    public static function fields(Task $task): array
    {
        return [
            'id' => $task->id,
            'parent_id' => $task->parent_id,
            'title' => $task->title,
            'type' => $task->type ?? 'task',
            'approval_status' => $task->approval_status,
            // M6.10 (Figma 153:25790): the decision's who, when and why (null while waiting).
            'approval_decided_by' => $task->approval_decided_by,
            'approval_decided_at' => $task->approval_decided_at?->utc()->toIso8601ZuluString(),
            'approval_comment' => $task->approval_comment,
            'follow_up_of' => $task->follow_up_of,
            'cover_file_id' => $task->cover_file_id,
            'assignee_sub' => $task->assignee_sub,
            // M7.2a (ADR-0027): every assignee in order; the first is the primary (= assignee_sub).
            'assignees' => $task->assignees(),
            'priority' => $task->priority,
            // M6.4 T5: the estimate in minutes (null = none).
            'estimate_minutes' => $task->estimate_minutes === null ? null : (int) $task->estimate_minutes,
            'start_on' => $task->start_on?->format('Y-m-d'),
            // All-day due dates are plain dates: no time zone can move them (spec 15.2).
            'due_on' => $task->due_on?->format('Y-m-d'),
            'due_at' => $task->due_at?->utc()->toIso8601ZuluString(),
            'position' => $task->position,
            'recurrence' => $task->recurrence,
            'completed' => $task->completed_at !== null,
            'completed_at' => $task->completed_at?->utc()->toIso8601ZuluString(),
            'completed_by' => $task->completed_by,
            'created_by' => $task->created_by,
            'version' => $task->version,
            'created_at' => $task->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $task->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}

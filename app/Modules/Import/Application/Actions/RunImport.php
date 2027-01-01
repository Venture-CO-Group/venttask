<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Collaboration\Domain\Contracts\CommentImports;
use App\Modules\Fields\Domain\Contracts\FieldImports;
use App\Modules\Files\Domain\Contracts\FileImports;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Import\Application\Queries\ImportPlan;
use App\Modules\Import\Domain\Contracts\AsanaApi;
use App\Modules\Import\Domain\Contracts\MondayApi;
use App\Modules\Import\Domain\Events\ImportProgressed;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\Model\ImportedAttachment;
use App\Modules\Import\Domain\Model\ImportedProject;
use App\Modules\Import\Domain\Model\ImportedTask;
use App\Modules\Import\Domain\SecretToken;
use App\Modules\Import\Infrastructure\Readers\Formats;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CausedEvent;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Projects\Domain\Contracts\ProjectImports;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tasks\Domain\Contracts\TaskImports;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\MemberInvitations;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 5 (spec 11.2, 11.4; rule 8): the run itself, in the background. Every imported entity gets
 * an external_refs row — the same source again updates it, never a second one. The run commits in
 * chunks so its progress shows and a cancel takes effect; everything it created is listed in
 * import_items, which is what its undo removes. No notification, one "imported" activity per task.
 */
final class RunImport
{
    private const CHUNK = 250;

    private const FILE_REFUSALS = ['asana' => 10, 'monday' => 2];

    /** @var array<string, string|null> "source|type|external id" → entity id, read once per file (no query per task) */
    private array $refs = [];

    /** @var array<string, true> tasks this run created */
    private array $createdNow = [];

    /** @var array<string, bool> */
    private array $private = [];

    /** M6.13: the language the imported actual time's note is written in (the importer's). */
    private ?string $noteLocale = null;

    /** @var array<string, true> "project|sub" already made a member in this run */
    private array $opened = [];

    /** Refusals in a row from the service that has the files; at FILE_REFUSALS the rest of the run does not ask again. */
    private int $fileRefusals = 0;

    /** @var array<string, array{attachment: ImportedAttachment, task: string}> by external id: to be downloaded once the chunk is saved */
    private array $waitingFiles = [];

    /** The file at hand is our own snapshot of an API. An uploaded one may name any file id: no token is used for it. */
    private bool $viaApi = false;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly ImportPlan $plan,
        private readonly ProjectImports $projects,
        private readonly ProjectMemberships $memberships,
        private readonly FieldImports $fields,
        private readonly Followers $followers,
        private readonly MemberInvitations $invitations,
        private readonly MembershipRole $roles,
        private readonly FileStorage $storage,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly Mailer $mailer,
        private readonly Messages $messages,
        private readonly AccountSettings $accounts,
        private readonly CommentImports $commentImports,
        private readonly FileImports $fileImports,
        private readonly AsanaApi $asana,
        private readonly AsanaConnection $asanaConnection,
        private readonly MondayApi $monday,
        private readonly MondayConnection $mondayConnection,
    ) {}

    public function handle(string $workspaceId, string $runId): void
    {
        $system = WorkspaceContext::scoped('system:import', $workspaceId, 'owner');
        $run = $this->scope->run($system, fn () => $this->db->table('import_runs')->where('id', $runId)->first());
        // "running" again: the worker stopped mid-way and the job was retried — it goes on where the
        // external_refs say it was (nothing is created twice), the checkpoint of spec 11.4.
        if ($run === null || ! in_array($run->status, ['queued', 'running'], true)) {
            return;
        }
        // Who started it must still be allowed to (spec 5.3) — their role as it is now.
        $role = $this->scope->run($system, fn (): ?string => $this->roles->of((string) $run->created_by, $workspaceId));
        $context = WorkspaceContext::scoped((string) $run->created_by, $workspaceId, $role ?? 'guest');
        if (! in_array($role, ['owner', 'admin'], true)) {
            $this->finish($context, $runId, 'failed', ['error' => 'import_not_allowed']);

            return;
        }

        try {
            $report = $this->run($context, $run);
            $this->finish($context, $runId, $report['cancelled'] ? 'cancelled' : 'done', $report);
        } catch (Throwable $e) {
            report($e);
            $this->finish($context, $runId, 'failed', ['error' => 'import_failed']);
        }
    }

    /** The job gave up (the worker died twice): the run fails and its token goes. */
    public function abandon(string $workspaceId, string $runId): void
    {
        $this->scope->run(WorkspaceContext::scoped('system:import', $workspaceId, 'owner'), function () use ($runId): void {
            $this->asanaConnection->forget($runId);
            $this->db->table('import_runs')->where('id', $runId)->whereIn('status', ['queued', 'running'])
                ->update(['status' => 'failed', 'error_code' => 'import_failed', 'finished_at' => now(), 'undo_until' => now()->addDays((int) config('venttask.asana.undo_days', 7)), 'updated_at' => now()]);
        });
    }

    /** @return array<string, mixed> */
    private function run(WorkspaceContext $context, object $run): array
    {
        $runId = (string) $run->id;
        $mapping = (array) (json_decode((string) ($run->mapping ?? 'null'), true) ?: []);
        $options = (array) (json_decode((string) ($run->options ?? 'null'), true) ?: []);
        $this->scope->run($context, fn () => $this->db->table('import_runs')->where('id', $runId)->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]));
        $files = $this->scope->run($context, fn (): array => $this->plan->projects($runId));
        $people = $this->people($context, $runId, (array) ($mapping['people'] ?? []), $files);

        $report = ['files' => [], 'warnings' => [], 'cancelled' => false, 'invited' => $people['invited'], 'email' => (bool) ($options['email_report'] ?? false)];
        $log = [['file', 'external_id', 'title', 'action', 'task_id']];
        $this->refs = $this->createdNow = $this->private = $this->opened = [];
        $this->noteLocale = null;
        $this->fileRefusals = 0;
        $this->waitingFiles = [];
        // The bar runs over what will be imported, not what the files hold (a filter leaves some out).
        $total = array_sum(array_map(fn (array $f): int => count($this->filtered($f['project']->tasks, (string) ($options['completed'] ?? 'all'))), $files));
        $done = 0;
        foreach ($files as $fileId => ['file' => $file, 'project' => $project]) {
            $this->viaApi = $file->external_id !== null;
            $result = $this->file($context, $runId, (string) $fileId, (string) $file->file_name, (string) $file->format, $project, $people, (array) ($mapping['fields'][$fileId] ?? []), $options, $done, $total, $log);
            $report['files'][] = $result;
            $done += $result['selected'];
            if ($result['cancelled']) {
                $report['cancelled'] = true;

                break;
            }
        }
        $report['warnings'] = $this->warnings($report['files'], $people);
        $report['log_key'] = $this->writeLog($context, $runId, $log);

        return $report;
    }

    /**
     * One source file into one project.
     *
     * @param  array{assign: array<string, string|null>, pending: array<string, string>, invited: int, unmapped: int}  $people
     * @param  array<string, array{action?: string, type?: string}>  $fieldMapping
     * @param  array<string, mixed>  $options
     * @param  list<list<string>>  $log
     * @return array<string, mixed>
     */
    private function file(WorkspaceContext $context, string $runId, string $fileId, string $fileName, string $format, ImportedProject $project, array $people, array $fieldMapping, array $options, int $before, int $total, array &$log): array
    {
        $source = Formats::source($format);
        $tasks = $this->filtered($project->tasks, (string) ($options['completed'] ?? 'all'));
        $result = ['file_id' => $fileId, 'file' => $fileName, 'project_id' => null, 'project' => $project->name, 'project_new' => false,
            'source' => count($project->tasks), 'selected' => count($tasks), 'skipped' => count($project->tasks) - count($tasks),
            'created' => 0, 'updated' => 0, 'unchanged' => 0, 'linked' => 0, 'subtasks' => 0, 'fields_skipped' => 0, 'cancelled' => false, 'origin' => $source, 'notices' => $project->notices];

        // The project, its sections, labels and fields: one transaction.
        $setup = $this->scope->run($context, function () use ($context, $runId, $fileId, $source, $project, $tasks, $fieldMapping, $options, &$result): array {
            $target = (array) ($options['targets'][$fileId] ?? ['mode' => 'new']);
            $projectId = $this->project($context, $runId, $source, $fileId, $project, $target, (string) ($options['visibility'] ?? 'workspace'), $result);
            [$sections, $newSections] = $this->projects->sections($context, $projectId, $project->sections);
            $this->items($context, $runId, 'section', $newSections);
            $tagNames = array_values(array_unique(array_merge(...array_map(fn (ImportedTask $t): array => $t->tags, $tasks ?: [new ImportedTask('', '')]))));
            [$labels, $newLabels] = $this->fields->labels($context, $tagNames);
            $this->items($context, $runId, 'label', $newLabels);
            $fields = [];
            foreach ($project->fields as $field) {
                $choice = (array) ($fieldMapping[$field->key] ?? []);
                if (($choice['action'] ?? 'create') === 'skip') {
                    continue;
                }
                $type = in_array($choice['type'] ?? null, ['text', 'number', 'select', 'multi_select', 'date', 'person', 'checkbox'], true) ? (string) $choice['type'] : $field->type;
                $made = $this->fields->field($context, $projectId, $field->name, $type, $type === 'select' || $type === 'multi_select' ? $this->optionsOf($field->key, $field->options, $tasks) : [], $field->colors);
                if ($made === null) {
                    $result['fields_skipped']++;

                    continue;
                }
                if ($made['created']) {
                    $this->items($context, $runId, 'field', [$made['id']]);
                }
                $fields[$field->key] = ['id' => $made['id'], 'type' => $type, 'options' => $made['options']];
            }

            return ['project_id' => $projectId, 'sections' => $sections, 'labels' => $labels, 'fields' => $fields];
        });
        $result['project_id'] = $setup['project_id'];

        // The tasks, parents before their subtasks, in chunks — each chunk its own transaction.
        $ids = [];
        $this->scope->run($context, fn () => $this->preload($source, 'task', array_map(fn (ImportedTask $t): string => $t->externalId, $tasks)));
        foreach (array_chunk($tasks, self::CHUNK) as $n => $chunk) {
            if ($this->cancelRequested($context, $runId)) {
                $result['cancelled'] = true;

                break;
            }
            $this->scope->run($context, function () use ($context, $runId, $source, $chunk, $setup, $people, $options, &$ids, &$result, &$log, $fileName): void {
                $writer = app(TaskImports::class); // a fresh writer per chunk: its list ends are read under this transaction's locks
                foreach ($chunk as $task) {
                    $this->task($context, $writer, $runId, $source, $task, $setup, $people, $options, $ids, $result, $log, $fileName);
                }
            });
            $this->files($context, $runId, $source, $result);
            $this->progress($context, $runId, ['step' => 'tasks', 'file' => $fileName, 'done' => $before + min(($n + 1) * self::CHUNK, count($tasks)), 'total' => $total]);
        }

        // Waiting on: only now are all the blockers there.
        $this->scope->run($context, function () use ($context, $source, $tasks, $ids, $setup): void {
            $writer = app(TaskImports::class);
            foreach ($tasks as $task) {
                $blockers = array_values(array_filter(array_map(fn (string $ext): ?string => $ids[$ext] ?? $this->refOf($source, 'task', $ext), $task->blockedBy)));
                if (isset($ids[$task->externalId]) && $blockers !== []) {
                    $writer->waitOn($context, $ids[$task->externalId], $blockers);
                }
            }
            // One change for the project: boards reload, search reindexes its tasks.
            $this->outbox->record(new ProjectChanged('imported', (string) $context->workspaceId, $setup['project_id'], $context->sub, cause: CausedEvent::IMPORT));
        });

        return $result;
    }

    /**
     * @param  array<string, mixed>  $setup
     * @param  array{assign: array<string, string|null>, pending: array<string, string>, invited: int, unmapped: int}  $people
     * @param  array<string, mixed>  $options
     * @param  array<string, string>  $ids  external id → task id, filled as tasks are written
     * @param  array<string, mixed>  $result
     * @param  list<list<string>>  $log
     */
    private function task(WorkspaceContext $context, TaskImports $writer, string $runId, string $source, ImportedTask $task, array $setup, array $people, array $options, array &$ids, array &$result, array &$log, string $fileName): void
    {
        $existing = $this->refOf($source, 'task', $task->externalId);
        $parent = $task->parentExternalId === null ? null : ($ids[$task->parentExternalId] ?? $this->refOf($source, 'task', $task->parentExternalId));
        // The first of the source's people who is a member here is the primary, the others stand beside (ADR-0027).
        $assignees = array_values(array_unique(array_filter(array_map(fn (string $key): ?string => $people['assign'][$key] ?? null, $task->people()))));
        $assignee = $assignees[0] ?? null;
        $keepDates = (bool) ($options['keep_dates'] ?? true);

        // Already imported in this run from another file (Asana multi-homing): also in this project.
        if ($existing !== null && isset($this->createdNow[$existing])) {
            $link = $writer->addToProject($context, $existing, $setup['project_id'], $task->section === null ? null : ($setup['sections'][$task->section] ?? null));
            if ($link !== null) {
                $this->items($context, $runId, 'project_task', [$link]); // the undo takes the task out of this project again
            }
            $ids[$task->externalId] = $existing;
            $result['linked']++;
            $log[] = [$fileName, $task->externalId, $task->title, 'linked', $existing];

            return;
        }

        $written = $writer->write($context, [
            'id' => $existing,
            'project_id' => $setup['project_id'],
            'section_id' => $task->section === null ? null : ($setup['sections'][$task->section] ?? null),
            'parent_id' => $parent,
            'title' => $task->title,
            'notes' => $task->notes,
            'assignee_sub' => $assignee,
            'co_assignees' => array_slice($assignees, 1),
            // A board's export has no e-mails: a person not matched this time must not empty the task.
            'keep_assignees' => $source === 'monday',
            'start_on' => $task->startOn,
            'due_on' => $task->dueOn,
            'due_at' => $task->dueAt,
            'completed_at' => $task->completedAt === null ? null : ($keepDates ? $task->completedAt : (new DateTimeImmutable)->format(DATE_ATOM)),
            'created_at' => $keepDates ? $task->createdAt : null,
            'source' => $source,
            // M6.2: Asana milestones and approvals keep their type (and an approval its status); a re-run updates them.
            'type' => $task->type((bool) ($options['milestones'] ?? true)),
            'approval_status' => $task->approval ? ($task->approvalStatus ?? 'pending') : null,
            // M6.4 T5: Asana's estimated time, when the source has one.
            ...($task->estimateMinutes === null ? [] : ['estimate_minutes' => $task->estimateMinutes]),
        ]);
        $id = $written['id'];
        $ids[$task->externalId] = $id;
        if ($existing === null) {
            // An upsert: the earlier reference may point at a task someone deleted since — it now points here.
            $this->db->table('external_refs')->upsert([['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'source' => $source, 'entity_type' => 'task', 'external_id' => $task->externalId, 'entity_id' => $id, 'run_id' => $runId, 'created_at' => now(), 'updated_at' => now()]],
                ['workspace_id', 'source', 'entity_type', 'external_id'], ['entity_id', 'run_id', 'updated_at']);
            $this->refs["{$source}|task|{$task->externalId}"] = $id;
            $this->createdNow[$id] = true;
            $this->items($context, $runId, 'task', [$id], 'created', $written['version']);
            $result['created']++;
        } elseif ($written['changed']) {
            $this->items($context, $runId, 'task', [$id], 'updated', $written['version']);
            $result['updated']++;
        } else {
            $result['unchanged']++;
        }
        if ($parent !== null) {
            $result['subtasks']++;
        }

        foreach ($assignees as $sub) {
            if ($this->isPrivate($setup['project_id']) && ! isset($this->opened[$setup['project_id'].'|'.$sub])) {
                // An assignee must see their task: a member if not one yet — an existing role is never lowered.
                $this->memberships->ensureMember($context, $setup['project_id'], $sub, 'editor');
                $this->opened[$setup['project_id'].'|'.$sub] = true;
            }
        }
        $waiting = array_values(array_intersect_key($people['pending'], array_flip($task->people())));
        foreach ($waiting as $email) {
            $this->db->table('import_pending_assignees')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'run_id' => $runId, 'email' => $email, 'task_id' => $id, 'project_id' => $setup['project_id'], 'additional' => count($task->people()) > 1, 'created_at' => now()]);
        }
        if ($task->assigneeKey !== null && $assignee === null && $waiting === []) {
            $result['unassigned_tasks'] = ($result['unassigned_tasks'] ?? 0) + 1;
        }
        $followers = array_values(array_unique(array_filter(array_map(fn (string $key): ?string => $people['assign'][$key] ?? null, $task->followerKeys))));
        if ($followers !== []) {
            $this->followers->add($context, $id, $followers);
        }
        $labels = array_values(array_filter(array_map(fn (string $tag): ?string => $setup['labels'][mb_strtolower(trim($tag))] ?? null, $task->tags)));
        $this->fields->tag($context, $id, array_values(array_filter($labels)));
        foreach ($setup['fields'] as $key => $field) {
            if (array_key_exists($key, $task->fields)) {
                $value = $task->fields[$key];
                if ($field['type'] === 'person') {
                    $value = array_values(array_filter(array_map(fn (string $k): ?string => $people['assign'][$k] ?? null, (array) $value)));
                }
                $this->fields->value($context, $id, $field['id'], $field['type'], $value, $field['options']);
            }
        }
        $this->comments($context, $runId, $source, $task, $id, $people, $result);
        $this->attachments($context, $runId, $source, $task, $id, $result);
        $this->timeEntries($context, $writer, $runId, $source, $task, $id, $people, $result);
        $this->actualTime($context, $writer, $runId, $task, $id, $result);
        $log[] = [$fileName, $task->externalId, $task->title, $existing === null ? 'created' : ($written['changed'] ? 'updated' : 'unchanged'), $id];
    }

    /**
     * M6.4 T5: Asana's time tracking entries, each once (also on a re-import), under the person they
     * map to; an entry of someone who maps to nobody here is not logged in anyone else's name.
     *
     * @param  array{assign: array<string, string|null>, pending: array<string, string>, invited: int, unmapped: int}  $people
     * @param  array<string, mixed>  $result
     */
    private function timeEntries(WorkspaceContext $context, TaskImports $writer, string $runId, string $source, ImportedTask $task, string $taskId, array $people, array &$result): void
    {
        foreach ($task->timeEntries as $entry) {
            if ($this->refOf($source, 'time_entry', $entry->externalId, false) !== null) {
                continue;
            }
            $sub = $entry->personKey === null ? null : ($people['assign'][$entry->personKey] ?? null);
            if ($sub === null) {
                $result['time_unattributed'] = ($result['time_unattributed'] ?? 0) + 1;

                continue;
            }
            $id = $writer->logTime($context, $taskId, $sub, $entry->minutes, $entry->enteredOn);
            $this->ref($context, $runId, $source, 'time_entry', $entry->externalId, $id);
            $this->items($context, $runId, 'time_entry', [$id]);
            $result['time_entries'] = ($result['time_entries'] ?? 0) + 1;
        }
    }

    /**
     * M6.13 (owner, H55 (5)): the Asana CSV's "Actual time" total has no author and no entries — it
     * becomes one entry in the name of whoever runs the import, dated at the task's completion day
     * (else its creation day), with a note in their language. Once per task (external_refs
     * "<task id>:actual_time"), also on a re-import; the run's undo takes it away. No notification.
     *
     * @param  array<string, mixed>  $result
     */
    private function actualTime(WorkspaceContext $context, TaskImports $writer, string $runId, ImportedTask $task, string $taskId, array &$result): void
    {
        if ($task->actualMinutes === null || $task->actualMinutes <= 0) {
            return;
        }
        $external = $task->externalId.':actual_time';
        if ($this->refOf('asana', 'time_entry', $external, false) !== null) {
            return;
        }
        $this->noteLocale ??= $this->accounts->locale($context->sub);
        $day = $task->actualOn ?? (new DateTimeImmutable('now', new DateTimeZone((string) $this->accounts->preferences($context->sub)['timezone'])))->format('Y-m-d');
        $id = $writer->logTime($context, $taskId, $context->sub, $task->actualMinutes, $day, $this->messages->format($this->noteLocale, 'import.actualTime.note'));
        $this->ref($context, $runId, 'asana', 'time_entry', $external, $id);
        $this->items($context, $runId, 'time_entry', [$id]);
        $result['actual_time'] = ($result['actual_time'] ?? 0) + 1;
        $result['actual_minutes'] = ($result['actual_minutes'] ?? 0) + $task->actualMinutes;
    }

    /**
     * Comments with their original author (a member by mapping, otherwise an external author) —
     * each only once, also on a re-import.
     *
     * @param  array{assign: array<string, string|null>, pending: array<string, string>, invited: int, unmapped: int}  $people
     * @param  array<string, mixed>  $result
     */
    private function comments(WorkspaceContext $context, string $runId, string $source, ImportedTask $task, string $taskId, array $people, array &$result): void
    {
        foreach ($task->comments as $comment) {
            if ($this->refOf($source, 'comment', $comment->externalId, false) !== null) {
                continue;
            }
            $author = $comment->authorKey === null ? null : ($people['assign'][$comment->authorKey] ?? null);
            $id = $this->commentImports->add($context, $taskId, $author, $comment->authorName, $comment->text, $comment->createdAt, $source);
            if ($id !== null) {
                $this->ref($context, $runId, $source, 'comment', $comment->externalId, $id);
                $this->items($context, $runId, 'comment', [$id]);
                $result['comments'] = ($result['comments'] ?? 0) + 1;
            }
        }
    }

    /**
     * Attachments in the source's own store wait for files(); one that lives elsewhere stays a link,
     * in a comment. Each only once, also when the source lists it twice.
     *
     * @param  array<string, mixed>  $result
     */
    private function attachments(WorkspaceContext $context, string $runId, string $source, ImportedTask $task, string $taskId, array &$result): void
    {
        foreach ($task->attachments as $attachment) {
            if (isset($this->waitingFiles[$attachment->externalId]) || $this->refOf($source, 'file', $attachment->externalId, false) !== null) {
                continue;
            }
            if ($attachment->isHosted() && $this->viaApi) {
                $this->waitingFiles[$attachment->externalId] = ['attachment' => $attachment, 'task' => $taskId];
            } else {
                $this->link($context, $runId, $source, $attachment, $taskId, $result);
            }
        }
    }

    /**
     * The chunk's files, once its tasks are saved: links for many at a time where the service counts
     * calls, the download outside a transaction (only from its hosts), then stored and scanned.
     *
     * @param  array<string, mixed>  $result
     */
    private function files(WorkspaceContext $context, string $runId, string $source, array &$result): void
    {
        $waiting = $this->waitingFiles;
        $this->waitingFiles = [];
        if ($waiting === []) {
            return;
        }
        $token = $this->scope->run($context, fn (): ?SecretToken => ($source === 'monday' ? $this->mondayConnection : $this->asanaConnection)->tokenFor($context, $runId));
        if ($token === null) {
            // Forgotten since (a draft left alone for a day): where the file can be opened is still worth keeping.
            $this->scope->run($context, function () use ($context, $runId, $source, $waiting, &$result): void {
                foreach ($waiting as ['attachment' => $attachment, 'task' => $taskId]) {
                    $this->link($context, $runId, $source, $attachment, $taskId, $result);
                }
            });

            return;
        }
        $api = $source === 'monday' ? $this->monday : $this->asana;
        $max = (int) config("venttask.{$source}.attachment_max_bytes");
        foreach (array_chunk($waiting, max(1, $api->linksPerCall())) as $some) {
            $urls = [];
            if ($this->fileRefusals < (self::FILE_REFUSALS[$source] ?? 1)) {
                try {
                    $urls = $api->downloadUrls($token, array_map(fn (array $w): string => $w['attachment']->externalId, $some));
                    $this->fileRefusals = 0;
                } catch (ImportRefused $e) {
                    $this->fileRefusals += in_array($e->errorCode(), ['import_monday_daily_limit', 'import_monday_token_rejected'], true) ? 100 : 1;
                }
            }
            foreach ($some as ['attachment' => $attachment, 'task' => $taskId]) {
                $url = $urls[$attachment->externalId] ?? null;
                $bytes = $url === null ? null : $api->download($token, $url, $max);
                $this->scope->run($context, function () use ($context, $runId, $source, $attachment, $taskId, $bytes, &$result): void {
                    $this->attached($context, $runId, $source, $attachment, $bytes === null ? null : $this->fileImports->store($context, $taskId, $attachment->name, $bytes), 'file', $result);
                });
            }
        }
    }

    /** @param  array<string, mixed>  $result */
    private function link(WorkspaceContext $context, string $runId, string $source, ImportedAttachment $attachment, string $taskId, array &$result): void
    {
        $id = $attachment->viewUrl === null ? null
            : $this->commentImports->add($context, $taskId, null, $source === 'monday' ? 'monday.com' : 'Asana', $attachment->name.' — '.$attachment->viewUrl, null, $source);
        $this->attached($context, $runId, $source, $attachment, $id, 'comment', $result);
    }

    /** @param  array<string, mixed>  $result */
    private function attached(WorkspaceContext $context, string $runId, string $source, ImportedAttachment $attachment, ?string $id, string $as, array &$result): void
    {
        if ($id === null) {
            $result['attachments_failed'] = ($result['attachments_failed'] ?? 0) + 1; // partial failure is not a failure: the report lists it

            return;
        }
        $this->ref($context, $runId, $source, 'file', $attachment->externalId, $id);
        $this->items($context, $runId, $as, [$id]);
        $result['attachments'] = ($result['attachments'] ?? 0) + 1;
    }

    private function ref(WorkspaceContext $context, string $runId, string $source, string $type, string $externalId, string $entityId): void
    {
        $this->db->table('external_refs')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'source' => $source, 'entity_type' => $type, 'external_id' => $externalId, 'entity_id' => $entityId, 'run_id' => $runId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * The target project: an existing one chosen, the one an earlier run of this source made, or a new one.
     *
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $result
     */
    private function project(WorkspaceContext $context, string $runId, string $source, string $fileId, ImportedProject $project, array $target, string $visibility, array &$result): string
    {
        $externalId = $project->externalId ?? 'file:'.mb_strtolower($project->name);
        if (($target['mode'] ?? 'new') === 'existing' && is_string($target['project_id'] ?? null) && $this->projects->canImportInto($context, $target['project_id'])) {
            $projectId = $target['project_id'];
        } else {
            $earlier = $this->refOf($source, 'project', $externalId);
            if ($earlier !== null && $this->projects->canImportInto($context, $earlier)) {
                $projectId = $earlier;
            } else {
                $name = is_string($target['name'] ?? null) && trim($target['name']) !== '' ? trim($target['name']) : $project->name;
                $projectId = $this->projects->create($context, $name, $visibility, $project->description);
                $this->db->table('external_refs')->upsert([['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'source' => $source, 'entity_type' => 'project', 'external_id' => $externalId, 'entity_id' => $projectId, 'run_id' => $runId, 'created_at' => now(), 'updated_at' => now()]], ['workspace_id', 'source', 'entity_type', 'external_id'], ['entity_id', 'run_id', 'updated_at']);
                $this->items($context, $runId, 'project', [$projectId]);
                $result['project_new'] = true;
            }
        }
        $this->db->table('import_sources')->where('id', $fileId)->update(['project_id' => $projectId, 'updated_at' => now()]);

        return $projectId;
    }

    /**
     * Who is who (step 3): a member, someone to invite (their tasks wait for them), or nobody.
     *
     * @param  array<string, array{action?: string, sub?: string|null}>  $choices
     * @param  array<string, array{file: object, project: ImportedProject}>  $files
     * @return array{assign: array<string, string|null>, pending: array<string, string>, invited: int, unmapped: int}
     */
    private function people(WorkspaceContext $context, string $runId, array $choices, array $files): array
    {
        $assign = [];
        $pending = [];
        $invited = 0;
        $unmapped = 0;
        foreach ($files as ['project' => $project]) {
            foreach ($project->people as $person) {
                if (array_key_exists($person->key, $assign) || isset($pending[$person->key])) {
                    continue;
                }
                $choice = (array) ($choices[$person->key] ?? []);
                $action = (string) ($choice['action'] ?? 'none');
                $sub = is_string($choice['sub'] ?? null) ? $choice['sub'] : null;
                // Only a member (not a guest) takes over tasks; their role is read inside the scope.
                if ($action === 'member' && $sub !== null && in_array($this->scope->run($context, fn (): ?string => $this->roles->of($sub, (string) $context->workspaceId)), ['owner', 'admin', 'member'], true)) {
                    $assign[$person->key] = $sub;
                } elseif ($action === 'invite' && $person->email !== null) {
                    $assign[$person->key] = null;
                    $pending[$person->key] = $person->email;
                    if ($this->scope->run($context, fn (): bool => $this->invitations->inviteMember($context, $person->email))) {
                        $invited++;
                    }
                } else {
                    $assign[$person->key] = null;
                    $unmapped++;
                }
            }
        }

        return ['assign' => $assign, 'pending' => $pending, 'invited' => $invited, 'unmapped' => $unmapped];
    }

    /**
     * spec 11.2 step 4: everything, the last six months of completed ones, or open only. A
     * subtask follows its parent.
     *
     * @param  list<ImportedTask>  $tasks
     * @return list<ImportedTask>
     */
    private function filtered(array $tasks, string $completed): array
    {
        if ($completed === 'all') {
            return $tasks;
        }
        $since = (new DateTimeImmutable)->modify('-6 months')->format('Y-m-d\TH:i:s\Z');
        $kept = [];
        $out = [];
        foreach ($tasks as $task) {
            if ($task->parentExternalId !== null) {
                if (isset($kept[$task->parentExternalId])) {
                    $kept[$task->externalId] = true;
                    $out[] = $task;
                }

                continue;
            }
            $keep = ! $task->completed() || ($completed === 'recent' && (string) $task->completedAt >= $since);
            if ($keep) {
                $kept[$task->externalId] = true;
                $out[] = $task;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $known
     * @param  list<ImportedTask>  $tasks
     * @return list<string>
     */
    private function optionsOf(string $key, array $known, array $tasks): array
    {
        $options = $known;
        foreach ($tasks as $task) {
            foreach ((array) ($task->fields[$key] ?? []) as $value) {
                if (is_string($value) && $value !== '' && ! in_array($value, $options, true)) {
                    $options[] = $value;
                }
            }
        }

        return $options;
    }

    /**
     * @param  list<array<string, mixed>>  $files
     * @param  array{assign: array<string, string|null>, pending: array<string, string>, invited: int, unmapped: int}  $people
     * @return list<array{code: string, count: int}>
     */
    private function warnings(array $files, array $people): array
    {
        $warnings = [];
        if ($people['pending'] !== []) {
            $warnings[] = ['code' => 'pending_assignees', 'count' => count($people['pending'])];
        }
        $unassigned = array_sum(array_map(fn (array $f): int => (int) ($f['unassigned_tasks'] ?? 0), $files));
        if ($unassigned > 0) {
            $warnings[] = ['code' => 'unassigned', 'count' => $unassigned]; // tasks, as the spec's example says ("14 tasks…")
        }
        $skipped = array_sum(array_column($files, 'fields_skipped'));
        if ($skipped > 0) {
            $warnings[] = ['code' => 'fields_limit', 'count' => $skipped];
        }
        $optionSkipped = array_sum(array_column($files, 'skipped'));
        if ($optionSkipped > 0) {
            $warnings[] = ['code' => 'completed_skipped', 'count' => $optionSkipped];
        }
        $lost = array_sum(array_map(fn (array $f): int => (int) ($f['attachments_failed'] ?? 0), $files));
        if ($lost > 0) {
            $warnings[] = ['code' => 'attachments_failed', 'count' => $lost];
        }
        $notices = [];
        foreach ($files as $file) {
            foreach ((array) ($file['notices'] ?? []) as $code => $count) {
                $notices[$code] = ($notices[$code] ?? 0) + (int) $count;
            }
        }
        foreach ($notices as $code => $count) {
            $warnings[] = ['code' => (string) $code, 'count' => $count];
        }

        return $warnings;
    }

    /**
     * The references of a whole file at once, the tasks among them checked alive in one go.
     *
     * @param  list<string>  $externalIds
     */
    private function preload(string $source, string $type, array $externalIds): void
    {
        foreach (array_chunk(array_values(array_unique($externalIds)), 1000) as $chunk) {
            $found = $this->db->table('external_refs')->where('source', $source)->where('entity_type', $type)->whereIn('external_id', $chunk)
                ->pluck('entity_id', 'external_id')->map(fn ($id): string => trim((string) $id))->all();
            $alive = $type === 'task' ? app(TaskImports::class)->versions(array_values($found)) : [];
            foreach ($chunk as $external) {
                $id = $found[$external] ?? null;
                $this->refs["{$source}|{$type}|{$external}"] = $id !== null && ($type !== 'task' || isset($alive[$id])) ? $id : null;
            }
        }
    }

    private function refOf(string $source, string $type, string $externalId, bool $mustExist = true): ?string
    {
        if ($mustExist && array_key_exists("{$source}|{$type}|{$externalId}", $this->refs)) {
            return $this->refs["{$source}|{$type}|{$externalId}"];
        }
        $id = $this->db->table('external_refs')->where('source', $source)->where('entity_type', $type)->where('external_id', $externalId)->value('entity_id');
        if (! is_string($id)) {
            return null;
        }
        if (! $mustExist) {
            return trim($id);
        }
        // A reference to something deleted (or trashed by an undo) is not a reference any more.
        $id = trim($id);
        $alive = $type === 'task' ? app(TaskImports::class)->versions([$id]) !== [] : $this->projects->exists($id);

        return $alive ? $id : null;
    }

    private function isPrivate(string $projectId): bool
    {
        return $this->private[$projectId] ??= $this->projects->isPrivate($projectId);
    }

    /** @param  list<string>  $ids */
    private function items(WorkspaceContext $context, string $runId, string $type, array $ids, string $action = 'created', ?int $version = null): void
    {
        foreach ($ids as $id) {
            $this->db->table('import_items')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'run_id' => $runId, 'entity_type' => $type, 'entity_id' => $id, 'action' => $action, 'version' => $version, 'created_at' => now()]);
        }
    }

    private function cancelRequested(WorkspaceContext $context, string $runId): bool
    {
        return $this->scope->run($context, fn (): bool => $this->db->table('import_runs')->where('id', $runId)->whereNotNull('cancel_requested_at')->exists());
    }

    /** @param  array<string, mixed>  $progress */
    private function progress(WorkspaceContext $context, string $runId, array $progress): void
    {
        $this->scope->run($context, function () use ($context, $runId, $progress): void {
            $this->db->table('import_runs')->where('id', $runId)->update(['progress' => json_encode($progress, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            $this->outbox->record(new ImportProgressed('progress', (string) $context->workspaceId, $runId, $context->sub));
        });
    }

    /** @param  list<list<string>>  $log */
    private function writeLog(WorkspaceContext $context, string $runId, array $log): ?string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return null;
        }
        foreach ($log as $line) {
            // A cell that a spreadsheet would run as a formula is written as text.
            fputcsv($stream, array_map(fn (string $cell): string => preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'".$cell : $cell, $line), ',', '"', '');
        }
        rewind($stream);
        $key = "{$context->workspaceId}/imports/{$runId}/log.csv";
        $this->storage->put($key, "\xEF\xBB\xBF".stream_get_contents($stream), 'text/csv');
        fclose($stream);

        return $key;
    }

    /** @param  array<string, mixed>  $report */
    private function finish(WorkspaceContext $context, string $runId, string $status, array $report): void
    {
        $this->scope->run($context, function () use ($context, $runId, $status, $report): void {
            $this->asanaConnection->forget($runId); // ADR-0010: the token ends with the run, success or failure
            $logKey = $report['log_key'] ?? null;
            unset($report['log_key']);
            $this->db->table('import_runs')->where('id', $runId)->update([
                'status' => $status, 'report' => json_encode($report, JSON_THROW_ON_ERROR), 'log_key' => $logKey, 'progress' => null,
                'error_code' => $report['error'] ?? null, 'finished_at' => now(),
                'undo_until' => $status === 'failed' && ! $this->db->table('import_items')->where('run_id', $runId)->exists() ? null : now()->addDays((int) config('venttask.asana.undo_days', 7)),
                'updated_at' => now(),
            ]);
            $this->audit->record('import.'.$status, $context->workspaceId, 'import_run', $runId, null, ['files' => count($report['files'] ?? [])], $context->sub);
            $this->outbox->record(new ImportProgressed($status, (string) $context->workspaceId, $runId, $context->sub));
        });
        if (($report['email'] ?? false) && $status !== 'failed') {
            $this->emailReport($context, $runId, $report);
        }
    }

    /**
     * The report in the starter's language, via ventMail (spec 11 / plan 10); a failure to send
     * does not undo a finished import.
     *
     * @param  array<string, mixed>  $report
     */
    private function emailReport(WorkspaceContext $context, string $runId, array $report): void
    {
        $email = $this->accounts->email($context->sub);
        if ($email === null) {
            return;
        }
        $locale = $this->accounts->locale($context->sub);
        $files = (array) ($report['files'] ?? []);
        $origins = array_values(array_unique(array_column($files, 'origin')));
        $values = ['source' => count($origins) === 1 ? $origins[0] : 'several', 'projects' => count($files), 'tasks' => array_sum(array_column($files, 'created')) + array_sum(array_column($files, 'updated')), 'warnings' => count((array) ($report['warnings'] ?? []))];
        $slug = $this->scope->run($context, fn (): string => (string) $this->db->table('workspaces')->where('id', $context->workspaceId)->value('slug'));
        try {
            $this->mailer->send('venttask_import_report', $email, $locale, [
                'subject' => $this->messages->format($locale, 'mail.import.subject', $values),
                'heading' => $this->messages->format($locale, 'mail.import.heading'),
                'summary' => $this->messages->format($locale, 'mail.import.summary', $values),
                'cta_label' => $this->messages->format($locale, 'mail.import.open'),
                'cta_url' => rtrim((string) config('app.url'), '/')."/w/{$slug}/import/{$runId}",
                'footer' => $this->messages->format($locale, 'mail.import.footer'),
                'locale' => $locale,
            ], "import-report:{$runId}");
        } catch (Throwable $e) {
            Log::warning('import.report_mail_failed', ['event' => 'import.report_mail_failed', 'workspace_id' => $context->workspaceId, 'run_id' => $runId, 'error' => $e::class]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Collaboration\Domain\Contracts\AutomationComments;
use App\Modules\Fields\Domain\Contracts\AutomationFieldWrites;
use App\Modules\Platform\Application\Queries\OutboxEventCause;
use App\Modules\Platform\Application\Support\EventCauses;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\EventCause;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\UserClock;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tasks\Domain\Events\AutomationNoticed;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * ADR-0022: one queued automation run. It runs as the rule's creator with their rights checked NOW
 * (rule 2): not a member any more → the rule pauses and the project admins hear it; no longer an
 * editor of the project → it pauses and the creator hears it; the task hidden from them → skipped.
 * Then the conditions on the task as it is, and the actions in order, all in one transaction through
 * the existing Actions (UpdateTask with the task's fresh version — If-Match, rule 7 —, PlaceTask,
 * CreateTask, Fields, Comments): the same policies, RLS, audit and outbox as by hand. What it writes
 * carries `automation:{rule}` and the deeper chain (EventCauses), and its timeline lines name the
 * rule. A 409 is retried once on a fresh read, then the run is a `conflict`. More than 100 runs of
 * the rule within a minute pause it (loop protection).
 */
final class RunAutomation
{
    public const RATE_PER_MINUTE = 100;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly AsMember $asMember,
        private readonly ManageAutomations $rules,
        private readonly OutboxEventCause $causes,
        private readonly TaskAccess $access,
        private readonly UpdateTask $update,
        private readonly PlaceTask $place,
        private readonly CreateTask $create,
        private readonly AutomationFieldWrites $fields,
        private readonly AutomationComments $comments,
        private readonly ActivityLog $activities,
        private readonly Followers $followers,
        private readonly Outbox $outbox,
        private readonly UserClock $clock,
    ) {}

    public function handle(string $workspaceId, string $runId): void
    {
        $system = WorkspaceContext::scoped(QueueAutomations::ACTOR, $workspaceId, 'owner');
        $claimed = $this->scope->run($system, fn () => $this->db->transaction(function () use ($runId): ?array {
            $run = $this->db->table('automation_runs')->where('id', $runId)->lockForUpdate()->first();
            if ($run === null || $run->status !== 'queued') {
                return null; // done already (at-least-once queue)
            }
            $rule = $this->db->table('automation_rules')->where('id', $run->rule_id)->first();
            if ($rule === null || $rule->deleted_at !== null || ! $rule->enabled || $rule->paused_reason !== null) {
                $this->finish($runId, 'skipped', 'rule_off');

                return null;
            }
            // Loop protection: a rule that ran more than 100 times in the last minute pauses.
            // Queued runs count too (a storm is caught as it is queued, not after it ran); the
            // due-date sweep's runs do not (a long list of due tasks is no loop).
            // A bulk action's runs are one (M7-terv: "a bulk-művelet egy eseményként"): distinct batches.
            $recent = (int) $this->db->table('automation_runs')->where('rule_id', $rule->id)->where('created_at', '>=', now()->subMinute())
                ->whereIn('status', ['queued', 'success', 'conflict', 'failed'])->where('event_id', 'not like', 'due:%')->where('id', '<>', $runId)
                ->where(fn ($q) => $q->whereNull('batch_id')->orWhere('batch_id', '<>', $run->batch_id ?? ''))
                ->selectRaw('count(distinct coalesce(batch_id, id)) as n')->value('n');
            if ($recent >= self::RATE_PER_MINUTE) {
                $this->rules->pause($rule, 'rate');
                $this->finish($runId, 'skipped', 'rate');

                return null;
            }
            if (! is_string($rule->created_by)) {
                $this->rules->pause($rule, 'erased', $this->rules->projectAdmins(trim((string) $rule->workspace_id), trim((string) $rule->project_id)));
                $this->finish($runId, 'skipped', 'creator_access');

                return null;
            }

            return ['run' => $run, 'rule' => $rule];
        }));
        if ($claimed === null) {
            return;
        }
        $run = $claimed['run'];
        $rule = $claimed['rule'];
        $creator = (string) $rule->created_by;
        $projectId = trim((string) $rule->project_id);

        $outcome = $this->asMember->run($creator, $workspaceId, fn (WorkspaceContext $context): array => $this->attempt($context, $run, $rule, $projectId));
        if ($outcome === null) {
            // The creator left the workspace: the rule stops; the project's admins hear it.
            $this->scope->run($system, fn () => $this->db->transaction(function () use ($rule, $runId, $workspaceId, $projectId): void {
                $this->rules->pause($rule, 'access', $this->rules->projectAdmins($workspaceId, $projectId));
                $this->finish($runId, 'skipped', 'creator_access');
            }));
        }
    }

    /** @return array{status: string} */
    private function attempt(WorkspaceContext $context, object $run, object $rule, string $projectId): array
    {
        $runId = (string) $run->id;
        $role = $this->db->transaction(fn () => $this->rules->creatorMayRun($rule));
        if (! $role) {
            $this->db->transaction(function () use ($rule, $runId): void {
                $this->rules->pause($rule, 'access');
                $this->finish($runId, 'skipped', 'creator_access');
            });

            return ['status' => 'skipped'];
        }
        $taskId = $run->task_id === null ? null : trim((string) $run->task_id);
        if ($taskId === null || $this->access->roleForId($context, $taskId) === null) {
            $this->db->transaction(fn () => $this->finish($runId, 'skipped', 'task_hidden'));

            return ['status' => 'skipped'];
        }
        $cause = str_starts_with((string) $run->event_id, 'due:') ? new EventCause : $this->causes->of((string) $run->event_id);
        $then = $cause->then((string) $rule->id);
        $conditions = json_decode((string) $rule->conditions, true) ?: [];
        $actions = json_decode((string) $rule->actions, true) ?: [];

        for ($try = 1; ; $try++) {
            try {
                $applied = $this->db->transaction(function () use ($context, $rule, $taskId, $projectId, $conditions, $actions, $then, $runId): ?array {
                    // Two jobs for one run (a lost job re-queued): only the one that finds it queued acts.
                    if ($this->db->table('automation_runs')->where('id', $runId)->lockForUpdate()->value('status') !== 'queued') {
                        return null;
                    }
                    $task = Task::query()->whereKey($taskId)->lockForUpdate()->first();
                    if ($task === null || ! $this->db->table('project_tasks')->where('task_id', $taskId)->where('project_id', $projectId)->exists()) {
                        $this->finish($runId, 'skipped', 'task_gone');

                        return null;
                    }
                    if (! $this->conditionsHold($task, $projectId, $conditions)) {
                        $this->finish($runId, 'skipped', 'conditions');

                        return null;
                    }
                    $done = EventCauses::within($then, fn (): array => $this->activities->asAutomation((string) $rule->id, (string) $rule->name,
                        fn (): array => $this->apply($context, $task, $projectId, $actions, (string) $rule->name)));
                    $this->finish($runId, 'success', null, $done);

                    return $done;
                });
                Log::info('automation.ran', ['event' => 'automation.ran', 'workspace_id' => $context->workspaceId, 'rule_id' => (string) $rule->id, 'run_id' => $runId, 'outcome' => $applied === null ? 'skipped' : 'success']);

                return ['status' => $applied === null ? 'skipped' : 'success'];
            } catch (VersionConflict) {
                if ($try === 2) {
                    $this->db->transaction(fn () => $this->finish($runId, 'conflict', 'version_conflict'));
                    Log::info('automation.conflict', ['event' => 'automation.conflict', 'workspace_id' => $context->workspaceId, 'rule_id' => (string) $rule->id, 'run_id' => $runId]);

                    return ['status' => 'conflict'];
                }
                // Someone wrote the task in between: once more, on a fresh read.
            } catch (Throwable $e) {
                $code = self::errorCode($e);
                $this->db->transaction(fn () => $this->finish($runId, 'failed', $code));
                Log::warning('automation.failed', ['event' => 'automation.failed', 'workspace_id' => $context->workspaceId, 'rule_id' => (string) $rule->id, 'run_id' => $runId, 'error' => $code]);

                return ['status' => 'failed'];
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $conditions
     */
    private function conditionsHold(Task $task, string $projectId, array $conditions): bool
    {
        foreach ($conditions as $c) {
            $value = $c['value'] ?? null;
            $ok = match ($c['field'] ?? null) {
                'priority' => ($task->priority === $value) === ($c['op'] === 'is'),
                'assignee' => match ($c['op']) {
                    'is' => in_array($value, $task->assignees(), true),
                    'is_not' => ! in_array($value, $task->assignees(), true),
                    'is_empty' => $task->assignees() === [],
                    default => $task->assignees() !== [],
                },
                'label' => in_array($value, $this->fields->labelsOf($task->id), true) === ($c['op'] === 'contains'),
                'section' => ($this->db->table('project_tasks')->where('task_id', $task->id)->where('project_id', $projectId)->value('section_id') === $value) === ($c['op'] === 'is'),
                'due_date' => match ($c['op']) {
                    'is_empty' => $task->due_on === null && $task->due_at === null,
                    'is_not_empty' => $task->due_on !== null || $task->due_at !== null,
                    default => $task->completed_at === null && (($task->due_at !== null && $task->due_at->isPast()) || ($task->due_on !== null && $task->due_on->format('Y-m-d') < now()->format('Y-m-d'))),
                },
                'title' => (mb_stripos($task->title, (string) $value) !== false) === ($c['op'] === 'contains'),
                default => false,
            };
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * The actions in order, each through its Action with the task's version as it is now.
     *
     * @param  list<array<string, mixed>>  $actions
     * @return list<string> the action types that changed something
     */
    private function apply(WorkspaceContext $context, Task $task, string $projectId, array $actions, string $ruleName): array
    {
        $done = [];
        $id = $task->id;
        $fresh = fn (): Task => Task::query()->whereKey($id)->firstOrFail();
        foreach ($actions as $a) {
            $type = (string) $a['type'];
            $current = $fresh();
            $changed = true;
            switch ($type) {
                case 'assign':
                    // ADR-0027: added to the list; on a task without one it becomes the primary.
                    $list = $current->assignees();
                    if (in_array($a['sub'], $list, true)) {
                        $changed = false;
                        break;
                    }
                    $this->update->handle($context, $id, $current->version, ['assignees' => [...$list, (string) $a['sub']]]);
                    break;
                case 'move_to_section':
                    if ($this->db->table('project_tasks')->where('task_id', $id)->where('project_id', $projectId)->value('section_id') === $a['section_id']) {
                        $changed = false;
                        break;
                    }
                    $this->place->move($context, $id, ['project_id' => $projectId, 'section_id' => (string) $a['section_id']]);
                    break;
                case 'set_field':
                    if ($a['field'] === 'priority') {
                        if ($current->priority === $a['value']) {
                            $changed = false;
                            break;
                        }
                        $this->update->handle($context, $id, $current->version, ['priority' => $a['value']]);
                    } else {
                        $this->fields->setField($context, $id, (string) $a['field'], $a['value'] ?? null, $current->version);
                    }
                    break;
                case 'add_label':
                    $changed = $this->fields->addLabel($context, $id, (string) $a['label_id'], $current->version);
                    break;
                case 'set_due_relative':
                    $due = $this->clock->today($context->sub)->modify('+'.(int) $a['days'].' days')->format('Y-m-d');
                    if ($current->due_on?->format('Y-m-d') === $due && $current->due_at === null) {
                        $changed = false;
                        break;
                    }
                    $this->update->handle($context, $id, $current->version, ['due_on' => $due]);
                    break;
                case 'complete':
                    if ($current->completed_at !== null) {
                        $changed = false;
                        break;
                    }
                    $this->update->handle($context, $id, $current->version, ['completed' => true]);
                    break;
                case 'add_comment':
                    $this->comments->post($context, $id, (string) $a['text']);
                    break;
                case 'create_subtask':
                    $this->create->handle($context, ['title' => (string) $a['title'], 'parent_id' => $id]);
                    break;
                case 'notify':
                    $to = match ($a['to']) {
                        'assignees' => $current->assignees(),
                        'followers' => $this->followers->of($id),
                        'task_creator' => array_values(array_filter([$current->created_by])),
                        default => [(string) $a['to']],
                    };
                    if ($to === []) {
                        $changed = false;
                        break;
                    }
                    $this->outbox->record(new AutomationNoticed((string) $context->workspaceId, $id, $context->sub, $ruleName, array_values(array_map('strval', $to))));
                    break;
            }
            if ($changed) {
                $done[] = $type;
            }
        }

        return $done;
    }

    /** @param  list<string>|null  $actions */
    private function finish(string $runId, string $status, ?string $error, ?array $actions = null): void
    {
        $this->db->table('automation_runs')->where('id', $runId)->update([
            'status' => $status, 'error_code' => $error, 'finished_at' => now(),
            ...($actions === null ? [] : ['actions' => json_encode($actions, JSON_THROW_ON_ERROR)]),
        ]);
    }

    /** What the log may say about a failure: a code, never a message with content in it. */
    private static function errorCode(Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return 'invalid';
        }
        if ($e instanceof HttpExceptionInterface) {
            return match ($e->getStatusCode()) {
                403 => 'forbidden',
                404 => 'not_found',
                422 => 'invalid',
                default => 'http_'.$e->getStatusCode(),
            };
        }
        if (method_exists($e, 'errorCode')) {
            $code = $e->errorCode();

            return is_string($code) ? substr($code, 0, 32) : 'error';
        }

        return 'error';
    }
}

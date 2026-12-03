<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Collaboration\Domain\Events\CommentChanged;
use App\Modules\Fields\Domain\Events\TaskFieldsChanged;
use App\Modules\Platform\Application\Queries\OutboxEventCause;
use App\Modules\Platform\Domain\Contracts\EventSubscriptions;
use App\Modules\Platform\Domain\EventCause;
use App\Modules\Tasks\Application\Jobs\RunAutomationJob;
use App\Modules\Tasks\Application\Queries\UserClock;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * ADR-0022: turns outbox events into automation runs. Through EventSubscriptions it sees each event
 * once and never an import's (rule 8). For every live rule of the task's projects whose trigger
 * matches, it writes ONE run row per (rule, event) — the unique pair is the idempotency — and queues
 * it on `automations`. Loop protection is decided here, before anything runs: a rule already in the
 * event's cause chain is skipped (`own_change`), and an event at depth 3 starts nothing more
 * (`stopped`). The due-date trigger has no event: dueSweep() makes one per task and due day.
 */
final class QueueAutomations
{
    public const CONSUMER = 'automations';

    public const ACTOR = 'system:automations';

    /** ADR-0022 (owner, 2026-12-01): a chain of rule runs is at most 3 deep. */
    public const MAX_DEPTH = 3;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly OutboxEventCause $causes,
        private readonly UserClock $clock,
    ) {}

    /**
     * Registers the handlers without building this class: it is resolved when an event arrives, so booting
     * the app (package:discover, config:cache — no drivers configured yet) never builds its dependencies.
     */
    public static function subscribe(EventSubscriptions $subscriptions): void
    {
        $subscriptions->subscribe(self::CONSUMER, [TaskChanged::class], fn (TaskChanged $e, string $id) => app(self::class)->task($e, $id));
        $subscriptions->subscribe(self::CONSUMER, [TaskFieldsChanged::class], fn (TaskFieldsChanged $e, string $id) => app(self::class)->fields($e, $id));
        $subscriptions->subscribe(self::CONSUMER, [CommentChanged::class], fn (CommentChanged $e, string $id) => app(self::class)->comment($e, $id));
    }

    public function task(TaskChanged $event, string $eventId): void
    {
        // A system's own repair (erasure, assignee drift) is nobody's change: it starts no rule.
        if (str_starts_with($event->actorSub, 'system:')) {
            return;
        }
        $v = $event->values;
        $triggers = [];
        if (in_array($event->kind, ['created', 'follow_up_created'], true)) {
            $triggers[] = ['type' => 'task.created'];
        }
        if ($event->kind === 'moved' && ($v['section_changed'] ?? false) === true && is_string($v['section_id'] ?? null) && is_string($v['project_id'] ?? null)) {
            $triggers[] = ['type' => 'task.moved_to_section', 'section_id' => $v['section_id'], 'project_id' => $v['project_id']];
        }
        if (($v['completed'] ?? null) === true && ($event->kind === 'updated' || ($event->kind === 'moved' && ($v['completed_changed'] ?? false) === true))) {
            $triggers[] = ['type' => 'task.completed'];
        }
        if ($event->kind === 'updated') {
            if (array_key_exists('priority', $v)) {
                $triggers[] = ['type' => 'field.changed', 'field' => 'priority'];
            }
            if (array_key_exists('assignees', $v) || array_key_exists('assignee_sub', $v)) {
                $triggers[] = ['type' => 'field.changed', 'field' => 'assignee'];
            }
            if (array_key_exists('due_on', $v) || array_key_exists('due_at', $v)) {
                $triggers[] = ['type' => 'field.changed', 'field' => 'due_date'];
            }
        }
        $this->queue($event->workspaceId, $event->taskId, $eventId, $triggers);
    }

    public function fields(TaskFieldsChanged $event, string $eventId): void
    {
        if ($event->kind === 'labels') {
            $this->queue($event->workspaceId, $event->taskId, $eventId, [['type' => 'field.changed', 'field' => 'labels']]);
        }
    }

    public function comment(CommentChanged $event, string $eventId): void
    {
        if ($event->kind === 'posted' && $event->taskId !== '') {
            $this->queue($event->workspaceId, $event->taskId, $eventId, [['type' => 'comment.added']]);
        }
    }

    /**
     * The due-date trigger (every 15 minutes, automations:due): for each live rule, its project's open
     * tasks due within the rule's days — the days counted in the creator's time zone. One run per
     * (rule, task, due day): a moved due date is a new day, the same one never runs twice.
     *
     * @return int runs queued
     */
    public function dueSweep(string $workspaceId, string $ruleId): int
    {
        return $this->in($workspaceId, function () use ($workspaceId, $ruleId): int {
            $rule = $this->db->table('automation_rules')->where('id', $ruleId)->whereNull('deleted_at')->where('enabled', true)->whereNull('paused_reason')->first();
            $trigger = $rule === null ? null : json_decode((string) $rule->trigger, true);
            if ($rule === null || ($trigger['type'] ?? null) !== 'due.approaching' || ! is_string($rule->created_by)) {
                return 0;
            }
            $zone = $this->clock->timeZone($rule->created_by);
            $today = $this->clock->today($rule->created_by);
            $until = $today->modify('+'.(int) ($trigger['days'] ?? 0).' days');
            $from = $today->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'));
            $to = $until->setTime(23, 59, 59)->setTimezone(new \DateTimeZone('UTC'));
            $tasks = $this->db->table('tasks as t')->join('project_tasks as pt', 'pt.task_id', '=', 't.id')
                ->where('pt.project_id', $rule->project_id)->whereNull('t.deleted_at')->whereNull('t.completed_at')
                ->where(fn ($q) => $q->whereBetween('t.due_on', [$today->format('Y-m-d'), $until->format('Y-m-d')])->orWhereBetween('t.due_at', [$from->format(DATE_ATOM), $to->format(DATE_ATOM)]))
                // Not the tasks this rule already ran for on their due day: the next 500 come next time.
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('automation_runs as r')->where('r.rule_id', $rule->id)->whereRaw("r.event_id like 'due:' || t.id || ':%'")->where('r.created_at', '>=', now()->subDays(32)))
                ->orderBy('t.id')->limit(500)->get(['t.id', 't.due_on', 't.due_at']);
            $queued = 0;
            foreach ($tasks as $task) {
                $day = $task->due_on !== null ? substr((string) $task->due_on, 0, 10) : (new \DateTimeImmutable((string) $task->due_at))->setTimezone($zone)->format('Y-m-d');
                $queued += $this->insert($workspaceId, $rule, trim((string) $task->id), "due:{$task->id}:{$day}", new EventCause) ? 1 : 0;
            }

            return $queued;
        });
    }

    /**
     * @param  list<array<string, string>>  $triggers
     */
    private function queue(string $workspaceId, string $taskId, string $eventId, array $triggers): void
    {
        if ($triggers === []) {
            return;
        }
        $this->in($workspaceId, function () use ($workspaceId, $taskId, $eventId, $triggers): void {
            $projects = $this->db->table('project_tasks')->where('task_id', $taskId)->pluck('project_id')->map(fn ($p): string => trim((string) $p))->all();
            if ($projects === []) {
                return; // a subtask or a private task: no project, no rules
            }
            $rules = $this->db->table('automation_rules')->whereIn('project_id', $projects)->whereNull('deleted_at')
                ->where('enabled', true)->whereNull('paused_reason')->orderBy('id')->get();
            $cause = null;
            foreach ($rules as $rule) {
                if (! $this->matches(json_decode((string) $rule->trigger, true) ?: [], trim((string) $rule->project_id), $triggers)) {
                    continue;
                }
                $cause ??= $this->causes->of($eventId);
                $this->insert($workspaceId, $rule, $taskId, $eventId, $cause);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $trigger  the rule's
     * @param  list<array<string, string>>  $events  what happened
     */
    private function matches(array $trigger, string $projectId, array $events): bool
    {
        foreach ($events as $e) {
            if (($trigger['type'] ?? null) !== $e['type']) {
                continue;
            }
            $ok = match ($e['type']) {
                'task.moved_to_section' => $e['project_id'] === $projectId && ($trigger['section_id'] ?? null) === $e['section_id'],
                'field.changed' => ($trigger['field'] ?? null) === $e['field'],
                default => true,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /** @return bool whether a run was queued (false: it existed already, or was decided here) */
    private function insert(string $workspaceId, object $rule, string $taskId, string $eventId, EventCause $cause): bool
    {
        $ruleId = (string) $rule->id;
        [$status, $error] = match (true) {
            $cause->contains($ruleId) => ['skipped', 'own_change'],
            $cause->depth() >= self::MAX_DEPTH => ['stopped', 'depth'],
            default => ['queued', null],
        };
        $id = (string) Str::ulid();
        $inserted = $this->db->table('automation_runs')->insertOrIgnore([
            'id' => $id, 'workspace_id' => $workspaceId, 'rule_id' => $ruleId, 'event_id' => $eventId, 'task_id' => $taskId,
            'status' => $status, 'error_code' => $error, 'depth' => min($cause->depth() + 1, self::MAX_DEPTH), 'batch_id' => $cause->batch,
            'created_at' => now(), 'finished_at' => $status === 'queued' ? null : now(),
        ]);
        if ($inserted === 0 || $status !== 'queued') {
            return false;
        }
        RunAutomationJob::dispatch($workspaceId, $id)->afterCommit();

        return true;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function in(string $workspaceId, \Closure $work): mixed
    {
        return $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner'), $work);
    }
}

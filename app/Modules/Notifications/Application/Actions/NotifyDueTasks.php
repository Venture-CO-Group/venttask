<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * spec 10: "my task is due tomorrow / today / overdue" — for the assignee, once a day each
 * (the event id carries the date), the day it becomes overdue only.
 */
final class NotifyDueTasks
{
    public const ACTOR = 'system:due';

    public function __construct(
        private readonly WorkspaceScope $scope,
        private readonly Notify $notify,
    ) {}

    /** @param  ConnectionInterface  $db  owner (every workspace) or a scoped connection */
    public function run(ConnectionInterface $db, DateTimeImmutable $today): int
    {
        $day = $today->format('Y-m-d');
        $kinds = ['due_today' => $day, 'due_tomorrow' => $today->modify('+1 day')->format('Y-m-d'), 'overdue' => $today->modify('-1 day')->format('Y-m-d')];
        $rows = $db->table('tasks')->whereNull('deleted_at')->whereNull('completed_at')->whereNotNull('assignee_sub')
            ->where(fn ($q) => $q->whereIn('due_on', array_values($kinds))->orWhereRaw("(due_at at time zone 'UTC')::date = any(?::date[])", ['{'.implode(',', $kinds).'}']))
            ->limit(20000)->get(['id', 'workspace_id', 'title', 'assignee_sub', 'due_on', 'due_at']);
        $sent = 0;
        foreach ($rows->groupBy('workspace_id') as $workspaceId => $tasks) {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, (string) $workspaceId, 'owner'), function () use ($db, $tasks, $kinds, $day, &$sent): void {
                foreach ($tasks as $task) {
                    $due = $task->due_on !== null ? substr((string) $task->due_on, 0, 10) : substr((string) $task->due_at, 0, 10);
                    $kind = array_search($due, $kinds, true);
                    if ($kind === false) {
                        continue;
                    }
                    $projects = $db->table('project_tasks')->where('task_id', $task->id)->pluck('project_id')->map(fn ($p): string => (string) $p)->all();
                    $sent += count($this->notify->people("due:{$task->id}:{$day}", (string) $task->workspace_id, (string) $kind, (string) $task->id, self::ACTOR,
                        [(string) $task->assignee_sub], $projects, ['title' => (string) $task->title, 'due_on' => $task->due_on === null ? null : $due, 'due_at' => $task->due_at === null ? null : (string) $task->due_at]));
                }
            });
        }

        return $sent;
    }
}

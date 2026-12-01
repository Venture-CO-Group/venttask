<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Application\Actions;

use App\Modules\Collaboration\Domain\Events\CommentChanged;
use App\Modules\Fields\Domain\Events\TaskFieldsChanged;
use App\Modules\Files\Domain\Events\FileChanged;
use App\Modules\Import\Domain\Events\ImportProgressed;
use App\Modules\Notifications\Domain\Events\InboxChanged;
use App\Modules\Platform\Domain\Events\OutboxRecorded;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Realtime\Infrastructure\ResourceChanged;
use App\Modules\Tasks\Application\Queries\TaskAudience;
use App\Modules\Tasks\Domain\Events\MyDayChanged;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns a committed domain change into one realtime message (ADR-0012) for the project channels
 * and the personal channels it concerns. Best effort: a failure here is logged, never the
 * request's failure — the next load shows the change anyway.
 */
final class BroadcastChange
{
    public function __construct(
        private readonly TaskAudience $audience,
        private readonly WorkspaceScope $scope,
        private readonly WorkspaceMembers $members,
    ) {}

    public function handle(OutboxRecorded $recorded): void
    {
        try {
            $event = $recorded->event;
            if ($event instanceof TaskChanged) {
                $this->task($event);
            } elseif ($event instanceof CommentChanged) {
                // The task's timeline changed: the same audience as the task, the comment never on the wire.
                $this->task(new TaskChanged('comment_'.$event->kind, $event->workspaceId, $event->taskId, $event->actorSub));
            } elseif ($event instanceof FileChanged && $event->taskId !== '') {
                // The task's files changed: the same audience as the task; never the file itself.
                $this->task(new TaskChanged('file_'.$event->kind, $event->workspaceId, $event->taskId, $event->actorSub));
            } elseif ($event instanceof TaskFieldsChanged) {
                // The task's labels or custom field values changed: the same audience as the task.
                $this->task(new TaskChanged('fields_'.$event->kind, $event->workspaceId, $event->taskId, $event->actorSub));
            } elseif ($event instanceof InboxChanged) {
                // Each person's own channel: their Inbox has something new (the badge, the list).
                foreach ($event->subs as $sub) {
                    $this->send('inbox', $sub, 'new', 'system:notifications', $event->workspaceId, ["user.{$sub}"]);
                }
            } elseif ($event instanceof MyDayChanged) {
                // Personal: only the person's own channel (their other devices) hears it.
                $this->send('my_day', $event->sub, $event->kind, $event->sub, $event->workspaceId, ["user.{$event->sub}"]);
            } elseif ($event instanceof ImportProgressed) {
                // The import's starter follows it on their own channel (wizard, progress toast).
                $this->send('import', $event->runId, $event->kind, 'system:import', $event->workspaceId, ["user.{$event->sub}"]);
            } elseif ($event instanceof ProjectChanged) {
                $this->send('project', $event->projectId, $event->kind, $event->actorSub, $event->workspaceId, ["project.{$event->workspaceId}.{$event->projectId}"]);
            }
        } catch (Throwable $e) {
            Log::warning('realtime_broadcast_failed', ['event' => 'realtime_broadcast_failed', 'exception' => $e::class]);
        }
    }

    private function task(TaskChanged $event): void
    {
        // The task's rows are behind RLS: read them in its workspace, as the person who changed it.
        // ('member' only shapes WorkspaceMembers: a non-guest sees the whole member list. The scope
        // itself sets the workspace and the sub; nothing in TaskAudience depends on the role.)
        $context = WorkspaceContext::scoped($event->actorSub, $event->workspaceId, 'member');
        [$audience, $memberSubs] = $this->scope->run($context, fn (): array => [
            $this->audience->of($event->taskId),
            array_column($this->members->handle($context), 'sub'),
        ]);
        $projects = array_unique([...$audience['project_ids'], ...$event->formerProjectIds]);
        // Only people still in the workspace hear about it on their own channel.
        $subs = array_intersect(array_unique([...$audience['subs'], ...$event->formerSubs]), $memberSubs);
        $channels = [
            ...array_map(fn (string $id): string => "project.{$event->workspaceId}.{$id}", $projects),
            ...array_map(fn (string $sub): string => "user.{$sub}", $subs),
        ];
        $this->send('task', $event->taskId, $event->kind, $event->actorSub, $event->workspaceId, array_values($channels));
    }

    /** @param  list<string>  $channels */
    private function send(string $type, string $id, string $change, string $actor, string $workspaceId, array $channels): void
    {
        if ($channels === []) {
            return;
        }
        broadcast(new ResourceChanged($type, $id, $change, $actor, $workspaceId, $channels))->toOthers();
    }
}

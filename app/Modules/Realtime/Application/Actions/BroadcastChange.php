<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Application\Actions;

use App\Modules\Platform\Domain\Events\OutboxRecorded;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Realtime\Infrastructure\ResourceChanged;
use App\Modules\Tasks\Application\Queries\TaskAudience;
use App\Modules\Tasks\Domain\Events\TaskChanged;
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
    ) {}

    public function handle(OutboxRecorded $recorded): void
    {
        try {
            $event = $recorded->event;
            if ($event instanceof TaskChanged) {
                $this->task($event);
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
        $audience = $this->scope->run(
            WorkspaceContext::scoped($event->actorSub, $event->workspaceId, 'member'),
            fn (): array => $this->audience->of($event->taskId),
        );
        $projects = array_unique([...$audience['project_ids'], ...$event->formerProjectIds]);
        $subs = array_unique([...$audience['subs'], ...$event->formerSubs]);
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

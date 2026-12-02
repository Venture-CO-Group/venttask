<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Actions;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Api\Domain\WebhookEvents;
use App\Modules\Collaboration\Application\Queries\CommentPayload;
use App\Modules\Collaboration\Domain\Events\CommentChanged;
use App\Modules\Platform\Application\Queries\OutboxEventTime;
use App\Modules\Platform\Domain\Contracts\EventSubscriptions;
use App\Modules\Projects\Application\Queries\ProjectPayload;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Tasks\Application\Queries\TaskFacts;
use App\Modules\Tasks\Application\Queries\TaskPayload;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Str;

/**
 * ADR-0021: turns domain changes into queued webhook deliveries. Task, comment and project changes
 * come from the outbox through EventSubscriptions (once per event, never an import's — rule 8);
 * member.joined from the in-process MemberJoined (it is not an outbox event: it gets an id of its own
 * here and is queued in the same step). Each payload is the /v1 shape, built with the endpoint
 * creator's live rights (DeliverWebhooks::enqueue).
 */
final class EnqueueWebhooks
{
    public const CONSUMER = 'webhooks';

    public function __construct(
        private readonly WorkspaceScope $scope,
        private readonly DeliverWebhooks $deliver,
        private readonly TaskFacts $facts,
        private readonly TaskPayload $tasks,
        private readonly CommentPayload $comments,
        private readonly ProjectPayload $projects,
        private readonly MembershipRole $roles,
        private readonly ProfileNames $names,
        private readonly OutboxEventTime $times,
    ) {}

    public function subscribe(EventSubscriptions $subscriptions): void
    {
        $subscriptions->subscribe(self::CONSUMER, [TaskChanged::class], fn (TaskChanged $e, string $id) => $this->task($e, $id));
        $subscriptions->subscribe(self::CONSUMER, [CommentChanged::class], fn (CommentChanged $e, string $id) => $this->comment($e, $id));
        $subscriptions->subscribe(self::CONSUMER, [ProjectChanged::class], fn (ProjectChanged $e, string $id) => $this->project($e, $id));
    }

    public function task(TaskChanged $event, string $eventId): void
    {
        $type = WebhookEvents::forTask($event->kind, $event->values);
        if ($type === null) {
            return;
        }
        $this->in($event->workspaceId, function () use ($event, $eventId, $type): void {
            $facts = $this->facts->of($event->taskId);
            if ($facts === null) {
                return;
            }
            $projects = array_values(array_unique([...$facts['project_ids'], ...$event->formerProjectIds]));
            $this->deliver->enqueue($event->workspaceId, $eventId, $type, $projects, $type === 'task.deleted'
                ? fn (WorkspaceContext $c): ?array => $this->tasks->visibleEvenTrashed($c, $event->taskId) ? ['id' => $event->taskId] : null
                : fn (WorkspaceContext $c): ?array => $this->tasks->of($c, $event->taskId), $this->times->of($eventId));
        });
    }

    public function comment(CommentChanged $event, string $eventId): void
    {
        $type = WebhookEvents::forComment($event->kind);
        if ($type === null || $event->taskId === '') {
            return;
        }
        $this->in($event->workspaceId, function () use ($event, $eventId, $type): void {
            $projects = $this->facts->of($event->taskId)['project_ids'] ?? [];
            $this->deliver->enqueue($event->workspaceId, $eventId, $type, $projects, fn (WorkspaceContext $c): ?array => $this->comments->of($c, $event->taskId, $event->commentId), $this->times->of($eventId));
        });
    }

    public function project(ProjectChanged $event, string $eventId): void
    {
        $type = WebhookEvents::forProject($event->kind);
        if ($type === null) {
            return;
        }
        $this->in($event->workspaceId, fn () => $this->deliver->enqueue($event->workspaceId, $eventId, $type, [$event->projectId], fn (WorkspaceContext $c): ?array => $this->projects->of($c, $event->projectId), $this->times->of($eventId)));
    }

    /** member.joined: who joined, their role and how (an invitation or the invite link). */
    public function memberJoined(MemberJoined $event): void
    {
        // Not an outbox event (HUMAN-QUEUE H77 (7)): it gets an id of its own and is queued right here.
        $eventId = (string) Str::ulid();
        $this->in($event->workspaceId, function () use ($event, $eventId): void {
            $role = $this->roles->of($event->sub, $event->workspaceId);
            if ($role === null) {
                return;
            }
            $name = $this->names->of([$event->sub])[$event->sub] ?? '';
            $this->deliver->enqueue($event->workspaceId, $eventId, 'member.joined', [], fn (WorkspaceContext $c): array => [
                'sub' => $event->sub, 'name' => $name, 'role' => $role, 'via' => $event->via,
            ]);
        });
    }

    /** @param \Closure(): mixed $work */
    private function in(string $workspaceId, \Closure $work): void
    {
        $this->scope->run(WorkspaceContext::scoped(WebhookEndpointGuard::ACTOR, $workspaceId, 'owner'), $work);
    }
}

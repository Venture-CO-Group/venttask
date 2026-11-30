<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\StatusHistory;
use App\Modules\Tasks\Application\Queries\TaskFacts;
use App\Modules\Tasks\Domain\Events\FormSubmitted;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.6 E3 (Figma 145:23561 "Notify project followers"): a new form response reaches the project's
 * followers who may still see it ("Project messages" group); the assignee hears it as an assignment
 * already. Nothing about the submitter is in the line — only the task.
 */
final class NotifyOnFormSubmission
{
    public const ACTOR = 'system:forms';

    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly WorkspaceScope $scope,
        private readonly StatusHistory $followers,
        private readonly ProjectAccess $access,
        private readonly MembershipRole $members,
        private readonly TaskFacts $facts,
        private readonly Notify $notify,
    ) {}

    public function handle(FormSubmitted $event): void
    {
        if (! $event->notifyFollowers) {
            return;
        }
        $this->processed->once('notifications', $event->eventId, function () use ($event): void {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner'), function () use ($event): void {
                $task = $this->facts->of($event->taskId);
                if ($task === null || $task['deleted']) {
                    return;
                }
                $context = app(WorkspaceContext::class);
                $people = array_values(array_filter($this->followers->followers($context, $event->projectId), function (string $sub) use ($event): bool {
                    $role = $this->members->of($sub, $event->workspaceId);

                    return $role !== null && $this->access->roleFor(WorkspaceContext::scoped($sub, $event->workspaceId, $role), $event->projectId) !== null;
                }));
                $this->notify->people($event->eventId, $event->workspaceId, 'form_submitted', $event->taskId, self::ACTOR, $people, [$event->projectId], ['title' => $task['title']]);
            });
        });
    }
}

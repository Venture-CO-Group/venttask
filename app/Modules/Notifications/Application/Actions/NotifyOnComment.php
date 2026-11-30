<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Collaboration\Application\Queries\CommentText;
use App\Modules\Collaboration\Domain\Events\CommentChanged;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Tasks\Application\Queries\TaskFacts;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** spec 10: "mentioned me" (the newly mentioned) and "comment on a task I follow" (its other followers). */
final class NotifyOnComment
{
    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly WorkspaceScope $scope,
        private readonly TaskFacts $facts,
        private readonly Followers $followers,
        private readonly Notify $notify,
        private readonly CommentText $comments,
    ) {}

    public function handle(CommentChanged $event): void
    {
        if (! in_array($event->kind, ['posted', 'edited'], true)) {
            return;
        }
        $this->processed->once('notifications', $event->eventId, function () use ($event): void {
            $this->scope->run(WorkspaceContext::scoped($event->actorSub, $event->workspaceId, 'member'), function () use ($event): void {
                $task = $this->facts->of($event->taskId);
                $text = $this->comments->of($event->commentId);
                if ($task === null || $task['deleted'] || ! is_string($text)) {
                    return;
                }
                $data = ['title' => $task['title'], 'excerpt' => mb_strimwidth($text, 0, 160, '…'), 'comment_id' => $event->commentId];
                // M6.6 E4: a comment on a proofing pin says where ("hero-v3.png #2").
                $pin = $this->comments->pinOf($event->commentId);
                if ($pin !== null) {
                    $data['pin'] = $pin;
                }
                $mentioned = $this->notify->people($event->eventId, $event->workspaceId, 'mentioned', $event->taskId, $event->actorSub, $event->mentions, $task['project_ids'], $data);
                if ($event->kind === 'posted') {
                    // Everyone else who follows it — the mentioned already heard, once is enough.
                    $others = array_values(array_diff($this->followers->of($event->taskId), $event->mentions, $mentioned));
                    $this->notify->people($event->eventId, $event->workspaceId, 'commented', $event->taskId, $event->actorSub, $others, $task['project_ids'], $data);
                }
            });
        });
    }
}

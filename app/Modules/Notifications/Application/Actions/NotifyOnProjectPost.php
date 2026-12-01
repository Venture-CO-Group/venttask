<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Collaboration\Application\Queries\PostFacts;
use App\Modules\Collaboration\Domain\Events\ProjectPostChanged;
use App\Modules\Notifications\Application\Queries\NotificationSettings;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Projects\Application\Queries\StatusHistory;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.6 E1 (dev note 2): a project post reaches the project's followers ("Project messages" — Inbox,
 * e-mail per their settings); someone mentioned in a post or a reply hears it as a mention; a reply
 * tells the post's author and the others in its thread. Never the author of the change, never who
 * cannot see the project (rule 2) or muted it; out of office routes as each one chose (Notify).
 */
final class NotifyOnProjectPost
{
    public const ACTOR = 'system:posts';

    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly WorkspaceScope $scope,
        private readonly PostFacts $facts,
        private readonly StatusHistory $followers,
        private readonly ProjectAccess $access,
        private readonly MembershipRole $members,
        private readonly ProjectNames $names,
        private readonly Notify $notify,
        private readonly NotificationSettings $settings,
    ) {}

    /** M6.10 extra 6: whether this person follows the projects they create (on by default). */
    private function followsOwn(string $sub): bool
    {
        return $this->settings->of($sub)['more']['follow_own_projects'];
    }

    public function handle(ProjectPostChanged $event): void
    {
        if (! in_array($event->kind, ['posted', 'edited', 'replied', 'reply_edited'], true)) {
            return;
        }
        $this->processed->once('notifications', $event->eventId, function () use ($event): void {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner'), function () use ($event): void {
                $reply = in_array($event->kind, ['replied', 'reply_edited'], true) ? $event->replyId : null;
                $post = $this->facts->of($event->postId, $reply);
                if ($post === null) {
                    return; // deleted before anyone heard of it
                }
                $context = app(WorkspaceContext::class);
                $data = [
                    'project_id' => $event->projectId, 'post_id' => $event->postId, 'reply_id' => $reply,
                    'title' => $this->names->of([$event->projectId], [])['projects'][$event->projectId]['name'] ?? '',
                    'excerpt' => mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $post['text']) ?? ''), 0, 160, '…'),
                ];
                $people = fn (array $subs): array => $this->seeing($context, $event->projectId, $subs);
                $mentioned = $this->notify->people($event->eventId, $event->workspaceId, 'post_mentioned', null, $event->actorSub, $people($event->mentions), [$event->projectId], $data);
                if ($event->kind === 'posted') {
                    $others = array_values(array_diff($this->followers->followers($context, $event->projectId, $this->followsOwn(...)), $event->mentions, $mentioned));
                    $this->notify->people($event->eventId, $event->workspaceId, 'project_post', null, $event->actorSub, $others, [$event->projectId], $data);
                } elseif ($event->kind === 'replied') {
                    $thread = array_values(array_diff([$post['author_sub'], ...$post['participants']], $event->mentions, $mentioned));
                    $this->notify->people($event->eventId, $event->workspaceId, 'post_reply', null, $event->actorSub, $people($thread), [$event->projectId], $data);
                }
            });
        });
    }

    /**
     * @param  list<string>  $subs
     * @return list<string> those who are members and may see the project today
     */
    private function seeing(WorkspaceContext $context, string $projectId, array $subs): array
    {
        return array_values(array_filter(array_unique($subs), function (string $sub) use ($context, $projectId): bool {
            $role = $this->members->of($sub, (string) $context->workspaceId);

            return $role !== null && $this->access->roleFor(WorkspaceContext::scoped($sub, (string) $context->workspaceId, $role), $projectId) !== null;
        }));
    }
}

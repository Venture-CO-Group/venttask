<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/**
 * M6.6 E1: a project post (or a reply to one) was posted, edited, deleted, restored, pinned or
 * reacted to (outbox → notifications, search, realtime). Ids only; `replyId` for a reply.
 */
final readonly class ProjectPostChanged implements OutboxEvent
{
    /** @param  list<string>  $mentions  subs newly mentioned by this change */
    public function __construct(
        public string $kind,
        public string $workspaceId,
        public string $projectId,
        public string $postId,
        public string $actorSub,
        public array $mentions = [],
        public ?string $replyId = null,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'project_id' => $this->projectId, 'post_id' => $this->postId, 'actor_sub' => $this->actorSub, 'mentions' => $this->mentions, 'reply_id' => $this->replyId];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self(
            (string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['project_id'], (string) $payload['post_id'], (string) $payload['actor_sub'],
            array_values(array_map('strval', (array) ($payload['mentions'] ?? []))), isset($payload['reply_id']) ? (string) $payload['reply_id'] : null, $eventId,
        );
    }
}

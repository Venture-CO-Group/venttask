<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Domain\Events;

use App\Modules\Platform\Domain\Contracts\CausedEvent;
use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** A comment was posted, edited, deleted, restored, pinned or reacted to (outbox → realtime, notifications). */
final readonly class CommentChanged implements CausedEvent, OutboxEvent
{
    /** @param  list<string>  $mentions  subs newly mentioned by this change */
    public function __construct(
        public string $kind,
        public string $workspaceId,
        public string $taskId,
        public string $commentId,
        public string $actorSub,
        public array $mentions = [],
        public string $eventId = '',
        /** M7.7 (ADR-0021): what caused it — CausedEvent::IMPORT for an import run (rule 8); null = a person */
        public ?string $cause = null,
    ) {}

    public function cause(): ?string
    {
        return $this->cause;
    }

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'task_id' => $this->taskId, 'comment_id' => $this->commentId, 'actor_sub' => $this->actorSub, 'mentions' => $this->mentions, ...($this->cause === null ? [] : ['cause' => $this->cause])];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self(
            (string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['task_id'], (string) $payload['comment_id'],
            (string) $payload['actor_sub'], array_values(array_map('strval', (array) ($payload['mentions'] ?? []))), $eventId,
            is_string($payload['cause'] ?? null) ? $payload['cause'] : null,
        );
    }
}

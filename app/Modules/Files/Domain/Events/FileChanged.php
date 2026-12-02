<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/**
 * A file was attached, scanned, removed or restored (outbox → realtime, notifications). M6.10: a
 * post's file has an empty taskId and its postId set (a task's file: postId empty). M7.2: a doc's
 * file has its docId set (and empty taskId / postId).
 */
final readonly class FileChanged implements OutboxEvent
{
    public function __construct(
        public string $kind,
        public string $workspaceId,
        public string $taskId,
        public string $fileId,
        public string $actorSub,
        public string $eventId = '',
        public string $postId = '',
        public string $docId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'task_id' => $this->taskId, 'file_id' => $this->fileId, 'actor_sub' => $this->actorSub, 'post_id' => $this->postId, 'doc_id' => $this->docId];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['task_id'], (string) $payload['file_id'], (string) $payload['actor_sub'], $eventId, (string) ($payload['post_id'] ?? ''), (string) ($payload['doc_id'] ?? ''));
    }
}

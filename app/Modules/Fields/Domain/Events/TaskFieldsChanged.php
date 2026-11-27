<?php

declare(strict_types=1);

namespace App\Modules\Fields\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** A task's labels or custom field values changed (outbox → realtime; the values never on the wire). */
final readonly class TaskFieldsChanged implements OutboxEvent
{
    public function __construct(
        public string $kind,
        public string $workspaceId,
        public string $taskId,
        public string $actorSub,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'task_id' => $this->taskId, 'actor_sub' => $this->actorSub];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['task_id'], (string) $payload['actor_sub'], $eventId);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** A project was created, changed, deleted or restored (outbox → search index, realtime, webhooks). */
final readonly class ProjectChanged implements OutboxEvent
{
    public function __construct(
        public string $kind,
        public string $workspaceId,
        public string $projectId,
        public string $actorSub,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'project_id' => $this->projectId, 'actor_sub' => $this->actorSub];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['project_id'], (string) $payload['actor_sub'], $eventId);
    }
}

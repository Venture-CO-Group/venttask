<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** M6.3 N6: someone posted a status update (outbox → the project's followers hear it). Ids only. */
final readonly class ProjectStatusPosted implements OutboxEvent
{
    public function __construct(
        public string $workspaceId,
        public string $projectId,
        public string $updateId,
        public string $actorSub,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['workspace_id' => $this->workspaceId, 'project_id' => $this->projectId, 'update_id' => $this->updateId, 'actor_sub' => $this->actorSub];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['workspace_id'], (string) $payload['project_id'], (string) $payload['update_id'], (string) $payload['actor_sub'], $eventId);
    }
}

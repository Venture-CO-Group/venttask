<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** M6.6 E2: a project doc was created, saved, moved, deleted or restored (outbox → search, realtime). Ids only. */
final readonly class ProjectDocChanged implements OutboxEvent
{
    /** @param  list<string>  $docIds  the page and, on delete / restore, its subpages */
    public function __construct(
        public string $kind,
        public string $workspaceId,
        public string $projectId,
        public array $docIds,
        public string $actorSub,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'project_id' => $this->projectId, 'doc_ids' => $this->docIds, 'actor_sub' => $this->actorSub];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self(
            (string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['project_id'],
            array_values(array_map('strval', (array) ($payload['doc_ids'] ?? []))), (string) $payload['actor_sub'], $eventId,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/**
 * An import moved on — progress, finished, failed, undone (outbox → the starter's own channel, so the
 * wizard and the progress toast follow it live; spec 11.2 step 5).
 */
final readonly class ImportProgressed implements OutboxEvent
{
    public function __construct(
        public string $kind,
        public string $workspaceId,
        public string $runId,
        public string $sub,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'run_id' => $this->runId, 'sub' => $this->sub];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['run_id'], (string) $payload['sub'], $eventId);
    }
}

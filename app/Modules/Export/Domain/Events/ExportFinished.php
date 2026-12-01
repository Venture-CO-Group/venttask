<?php

declare(strict_types=1);

namespace App\Modules\Export\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** A workspace archive (or, M6.10, a large project export) is ready (or failed) — outbox → the requester's Inbox and a letter, spec 11.6. */
final readonly class ExportFinished implements OutboxEvent
{
    public function __construct(
        public string $kind,
        public string $workspaceId,
        public string $exportId,
        public string $sub,
        public string $eventId = '',
        /** M6.10: a project export (null: the workspace archive) and when its link dies. */
        public ?string $projectId = null,
        public ?string $expiresAt = null,
    ) {}

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'export_id' => $this->exportId, 'sub' => $this->sub, 'project_id' => $this->projectId, 'expires_at' => $this->expiresAt];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['export_id'], (string) $payload['sub'], $eventId,
            is_string($payload['project_id'] ?? null) ? $payload['project_id'] : null, is_string($payload['expires_at'] ?? null) ? $payload['expires_at'] : null);
    }
}

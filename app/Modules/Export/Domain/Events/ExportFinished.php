<?php

declare(strict_types=1);

namespace App\Modules\Export\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** A workspace archive is ready (or failed) — outbox → the requester's Inbox and a letter, spec 11.6. */
final readonly class ExportFinished implements OutboxEvent
{
    public function __construct(
        public string $kind,
        public string $workspaceId,
        public string $exportId,
        public string $sub,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'export_id' => $this->exportId, 'sub' => $this->sub];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['export_id'], (string) $payload['sub'], $eventId);
    }
}

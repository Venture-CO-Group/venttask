<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** Someone's My Day changed — planned, removed, reordered (outbox → their other devices, realtime). */
final readonly class MyDayChanged implements OutboxEvent
{
    public function __construct(
        public string $kind,
        public string $sub,
        public string $workspaceId,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'sub' => $this->sub, 'workspace_id' => $this->workspaceId];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['kind'], (string) $payload['sub'], (string) $payload['workspace_id'], $eventId);
    }
}

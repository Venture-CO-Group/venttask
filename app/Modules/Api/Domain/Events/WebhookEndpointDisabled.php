<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/**
 * ADR-0021: an endpoint was switched off automatically — `failing` (3 days of failed deliveries: its
 * creator hears it), `creator_lost_access` / `creator_erased` (the workspace's other admins hear it).
 * $label is the host and path without the query (never a token in it). Outbox → Notifications (Inbox).
 */
final readonly class WebhookEndpointDisabled implements OutboxEvent
{
    /** @param list<string> $recipients */
    public function __construct(
        public string $workspaceId,
        public string $endpointId,
        public string $reason,
        public string $label,
        public array $recipients,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['workspace_id' => $this->workspaceId, 'endpoint_id' => $this->endpointId, 'reason' => $this->reason, 'label' => $this->label, 'recipients' => $this->recipients];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self(
            (string) $payload['workspace_id'], (string) $payload['endpoint_id'], (string) $payload['reason'], (string) $payload['label'],
            array_values(array_map('strval', (array) ($payload['recipients'] ?? []))), $eventId,
        );
    }
}

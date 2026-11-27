<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** Someone's Inbox has something new (outbox → realtime on their own channel). */
final readonly class InboxChanged implements OutboxEvent
{
    /** @param  list<string>  $subs */
    public function __construct(
        public string $workspaceId,
        public array $subs,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['workspace_id' => $this->workspaceId, 'subs' => $this->subs];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['workspace_id'], array_values(array_map('strval', (array) ($payload['subs'] ?? []))), $eventId);
    }
}

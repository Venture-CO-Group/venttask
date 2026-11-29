<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/**
 * spec 23.2 T8: a reminder reached its owner's Inbox. The hook point for the browser push (M6.7,
 * spec 23.7): a listener on this event sends the push; until then nothing listens.
 */
final readonly class ReminderFired implements OutboxEvent
{
    public function __construct(
        public string $workspaceId,
        public string $sub,
        public string $taskId,
        public string $reminderId,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['workspace_id' => $this->workspaceId, 'sub' => $this->sub, 'task_id' => $this->taskId, 'reminder_id' => $this->reminderId];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['workspace_id'], (string) $payload['sub'], (string) $payload['task_id'], (string) $payload['reminder_id'], $eventId);
    }
}

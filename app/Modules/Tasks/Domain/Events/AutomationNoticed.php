<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/**
 * ADR-0022: an automation rule's "Notify" action — a line about the task for these people, from the
 * rule's creator. Notifications drops anyone who cannot see the task (rule 2). Outbox → Inbox.
 */
final readonly class AutomationNoticed implements OutboxEvent
{
    /** @param list<string> $recipients */
    public function __construct(
        public string $workspaceId,
        public string $taskId,
        public string $actorSub,
        public string $ruleName,
        public array $recipients,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['workspace_id' => $this->workspaceId, 'task_id' => $this->taskId, 'actor_sub' => $this->actorSub, 'rule_name' => $this->ruleName, 'recipients' => $this->recipients];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self(
            (string) $payload['workspace_id'], (string) $payload['task_id'], (string) $payload['actor_sub'], (string) $payload['rule_name'],
            array_values(array_map('strval', (array) ($payload['recipients'] ?? []))), $eventId,
        );
    }
}

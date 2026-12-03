<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/**
 * ADR-0022: an automation rule paused itself — `rate` (more than 100 runs in a minute: its creator
 * hears it), `access` (its creator can no longer edit the project: the creator, or — when they left
 * the workspace — the project's admins hear it), `erased`. Outbox → Notifications (Inbox).
 */
final readonly class AutomationPaused implements OutboxEvent
{
    /** @param list<string> $recipients */
    public function __construct(
        public string $workspaceId,
        public string $projectId,
        public string $ruleId,
        public string $ruleName,
        public string $reason,
        public array $recipients,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['workspace_id' => $this->workspaceId, 'project_id' => $this->projectId, 'rule_id' => $this->ruleId, 'rule_name' => $this->ruleName, 'reason' => $this->reason, 'recipients' => $this->recipients];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self(
            (string) $payload['workspace_id'], (string) $payload['project_id'], (string) $payload['rule_id'], (string) $payload['rule_name'], (string) $payload['reason'],
            array_values(array_map('strval', (array) ($payload['recipients'] ?? []))), $eventId,
        );
    }
}

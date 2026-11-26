<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** A task was created, updated, moved, deleted or restored (outbox → search, realtime, notifications). */
final readonly class TaskChanged implements OutboxEvent
{
    public function __construct(
        public string $kind,
        public string $workspaceId,
        public string $taskId,
        public string $actorSub,
        public string $eventId = '',
        /** @var list<string> projects the task was in before this change (it may have left them) */
        public array $formerProjectIds = [],
        /** @var list<string> people it concerned before this change (e.g. the previous assignee) */
        public array $formerSubs = [],
    ) {}

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'task_id' => $this->taskId, 'actor_sub' => $this->actorSub, 'former_project_ids' => $this->formerProjectIds, 'former_subs' => $this->formerSubs];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self(
            (string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['task_id'], (string) $payload['actor_sub'], $eventId,
            array_values(array_map('strval', (array) ($payload['former_project_ids'] ?? []))),
            array_values(array_map('strval', (array) ($payload['former_subs'] ?? []))),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Events;

use App\Modules\Platform\Domain\Contracts\CausedEvent;
use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** A task was created, updated, moved, deleted or restored (outbox → search, realtime, notifications). */
final readonly class TaskChanged implements CausedEvent, OutboxEvent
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
        /** @var list<string> the fields this change set (e.g. assignee_sub, completed, due_on) */
        public array $fields = [],
        /**
         * @var array<string, mixed> the new values of the fields others are told about (assignee_sub,
         *                           completed, due_on, due_at) — as this change set them, not as they
         *                           are when the event is delivered
         */
        public array $values = [],
        /** M7.7 (ADR-0021): what caused it — CausedEvent::IMPORT for an import run (rule 8); null = a person */
        public ?string $cause = null,
    ) {}

    public function cause(): ?string
    {
        return $this->cause;
    }

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'task_id' => $this->taskId, 'actor_sub' => $this->actorSub, 'former_project_ids' => $this->formerProjectIds, 'former_subs' => $this->formerSubs, 'fields' => $this->fields, 'values' => $this->values, ...($this->cause === null ? [] : ['cause' => $this->cause])];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self(
            (string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['task_id'], (string) $payload['actor_sub'], $eventId,
            array_values(array_map('strval', (array) ($payload['former_project_ids'] ?? []))),
            array_values(array_map('strval', (array) ($payload['former_subs'] ?? []))),
            array_values(array_map('strval', (array) ($payload['fields'] ?? []))),
            is_array($payload['values'] ?? null) ? $payload['values'] : [],
            is_string($payload['cause'] ?? null) ? $payload['cause'] : null,
        );
    }
}

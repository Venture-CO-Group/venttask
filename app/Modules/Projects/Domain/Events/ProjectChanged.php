<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Events;

use App\Modules\Platform\Domain\Contracts\CausedEvent;
use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** A project was created, changed, deleted or restored (outbox → search index, realtime, webhooks). */
final readonly class ProjectChanged implements CausedEvent, OutboxEvent
{
    public function __construct(
        public string $kind,
        public string $workspaceId,
        public string $projectId,
        public string $actorSub,
        public string $eventId = '',
        /** @var list<string> M7.11: what changed, when it matters to others (e.g. visibility, member_removed) */
        public array $fields = [],
        /** M7.7 (ADR-0021): what caused it — CausedEvent::IMPORT for an import run (rule 8); null = a person */
        public ?string $cause = null,
    ) {}

    public function cause(): ?string
    {
        return $this->cause;
    }

    public function outboxPayload(): array
    {
        return ['kind' => $this->kind, 'workspace_id' => $this->workspaceId, 'project_id' => $this->projectId, 'actor_sub' => $this->actorSub, 'fields' => $this->fields, ...($this->cause === null ? [] : ['cause' => $this->cause])];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['kind'], (string) $payload['workspace_id'], (string) $payload['project_id'], (string) $payload['actor_sub'], $eventId,
            array_values(array_map('strval', (array) ($payload['fields'] ?? []))),
            is_string($payload['cause'] ?? null) ? $payload['cause'] : null);
    }
}

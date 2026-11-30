<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** M6.6 E3: a public form made a task (ids only — the submitter's data never goes through the outbox). */
final readonly class FormSubmitted implements OutboxEvent
{
    public function __construct(
        public string $workspaceId,
        public string $projectId,
        public string $formId,
        public string $taskId,
        public bool $notifyFollowers,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['workspace_id' => $this->workspaceId, 'project_id' => $this->projectId, 'form_id' => $this->formId, 'task_id' => $this->taskId, 'notify_followers' => $this->notifyFollowers];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['workspace_id'], (string) $payload['project_id'], (string) $payload['form_id'], (string) $payload['task_id'], (bool) $payload['notify_followers'], $eventId);
    }
}

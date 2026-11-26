<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Events;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;

/** The 30-day trash of a workspace was emptied (search index, realtime drop these ids for good). */
final readonly class TrashPurged implements OutboxEvent
{
    /**
     * @param  list<string>  $projectIds
     * @param  list<string>  $taskIds
     */
    public function __construct(
        public string $workspaceId,
        public array $projectIds,
        public array $taskIds,
        public string $eventId = '',
    ) {}

    public function outboxPayload(): array
    {
        return ['workspace_id' => $this->workspaceId, 'project_ids' => $this->projectIds, 'task_ids' => $this->taskIds];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self((string) $payload['workspace_id'], array_map('strval', (array) $payload['project_ids']), array_map('strval', (array) $payload['task_ids']), $eventId);
    }
}

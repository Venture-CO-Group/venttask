<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Events;

/**
 * M7.9 (owner decision, 2026-12-02): a workspace-visible project became private. Dispatched in the
 * same transaction as the change (not through the outbox): whatever must stop at once — the
 * project's public board link — stops before the change commits, and cannot revive later.
 */
final readonly class ProjectMadePrivate
{
    public function __construct(
        public string $workspaceId,
        public string $projectId,
        public string $actorSub,
    ) {}
}

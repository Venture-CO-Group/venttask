<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Events;

/**
 * M7.6: the owner deleted the workspace (M6.12). Dispatched inside the deletion's transaction and
 * workspace scope, so a listener's writes commit (or roll back) with it — e.g. every API key of the
 * workspace is revoked at once (ADR-0020).
 */
final readonly class WorkspaceDeleted
{
    public function __construct(public string $workspaceId, public string $actorSub) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * The task timeline (spec 8.2, 15.2): append-only lines — who changed what, from what to what.
 * Called inside the transaction of the change, so a change and its line exist together or not at all.
 */
interface ActivityLog
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(WorkspaceContext $context, string $taskId, string $kind, ?array $before, ?array $after): void;
}

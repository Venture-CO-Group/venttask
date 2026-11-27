<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * A member leaves the workspace (spec 5.4): their tasks stay; the open ones assigned to them go to
 * someone else or to nobody — the remover's choice — and they stop following tasks here.
 */
interface MemberHandover
{
    /** Open (not completed, not trashed) tasks assigned to the person in this workspace. */
    public function openAssigned(string $sub): int;

    /** @return int tasks handed over */
    public function handOver(WorkspaceContext $context, string $fromSub, ?string $toSub): int;
}

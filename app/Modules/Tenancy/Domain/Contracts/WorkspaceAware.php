<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/** A queued job that touches tenant data. Pair it with the WithWorkspaceContext job middleware. */
interface WorkspaceAware
{
    public function workspaceContext(): ?WorkspaceContext;
}

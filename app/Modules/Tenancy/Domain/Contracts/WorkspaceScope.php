<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;

interface WorkspaceScope
{
    /**
     * Runs $callback in a database transaction with app.workspace_ids set (SET LOCAL) to the
     * context's workspaces, restoring the previous value afterwards.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(WorkspaceContext $context, Closure $callback): mixed;
}

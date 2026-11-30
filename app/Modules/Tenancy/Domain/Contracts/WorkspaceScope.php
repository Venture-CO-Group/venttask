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

    /**
     * The same scope on another database connection (its own session): the transaction commits on
     * its own, apart from the request's. On the default connection it is run() (nested).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runOn(string $connection, WorkspaceContext $context, Closure $callback): mixed;
}

<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Infrastructure;

use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;

final class PostgresWorkspaceScope implements WorkspaceScope
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function run(WorkspaceContext $context, Closure $callback): mixed
    {
        $nested = $this->db->transactionLevel() > 0;
        $previous = $nested
            ? (string) ($this->db->selectOne("select current_setting('app.workspace_ids', true) as v")->v ?? '')
            : '';

        // The same context feeds the BelongsToWorkspace Eloquent scope (second line) for the run —
        // in requests and in queued jobs alike — and is released afterwards, so a long-running
        // worker never hands one job's context to the next.
        $container = Container::getInstance();
        $outerContext = $container->bound(WorkspaceContext::class) ? $container->make(WorkspaceContext::class) : null;
        $container->instance(WorkspaceContext::class, $context);

        try {
            return $this->transactional($context, $callback, $nested, $previous);
        } finally {
            $outerContext instanceof WorkspaceContext
                ? $container->instance(WorkspaceContext::class, $outerContext)
                : $container->forgetInstance(WorkspaceContext::class);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function transactional(WorkspaceContext $context, Closure $callback, bool $nested, string $previous): mixed
    {
        return $this->db->transaction(function () use ($context, $callback, $nested, $previous): mixed {
            $this->set('{'.implode(',', $context->workspaceIds).'}');

            $result = $callback();

            // On failure there is nothing to restore: the rollback (to the savepoint) reverts
            // set_config. On success at the outermost level, COMMIT clears it. Only a nested
            // success inherits our value, so hand the outer scope its own list back.
            if ($nested) {
                $this->set($previous);
            }

            return $result;
        });
    }

    private function set(string $value): void
    {
        $this->db->select("select set_config('app.workspace_ids', ?, true)", [$value]);
    }
}

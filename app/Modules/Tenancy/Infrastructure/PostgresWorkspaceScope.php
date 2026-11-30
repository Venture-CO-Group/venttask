<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Infrastructure;

use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

final class PostgresWorkspaceScope implements WorkspaceScope
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function run(WorkspaceContext $context, Closure $callback): mixed
    {
        $nested = $this->db->transactionLevel() > 0;
        $previous = $nested
            ? $this->db->selectOne("select coalesce(current_setting('app.workspace_ids', true), '') as ids, coalesce(current_setting('app.sub', true), '') as sub")
            : null;

        // The same context feeds the BelongsToWorkspace Eloquent scope (second line) for the run —
        // in requests and in queued jobs alike — and is released afterwards, so a long-running
        // worker never hands one job's context to the next.
        $container = Container::getInstance();
        $outerContext = $container->bound(WorkspaceContext::class) ? $container->make(WorkspaceContext::class) : null;
        $container->instance(WorkspaceContext::class, $context);

        try {
            return $this->transactional($context, $callback, $previous);
        } finally {
            $outerContext instanceof WorkspaceContext
                ? $container->instance(WorkspaceContext::class, $outerContext)
                : $container->forgetInstance(WorkspaceContext::class);
        }
    }

    public function runOn(string $connection, WorkspaceContext $context, Closure $callback): mixed
    {
        /** @var DatabaseManager $manager */
        $manager = Container::getInstance()->make('db');

        return (new self($manager->connection($connection)))->run($context, $callback);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function transactional(WorkspaceContext $context, Closure $callback, ?object $previous): mixed
    {
        return $this->db->transaction(function () use ($context, $callback, $previous): mixed {
            $this->set('{'.implode(',', $context->workspaceIds).'}', $context->sub);

            $result = $callback();

            // On failure there is nothing to restore: the rollback (to the savepoint) reverts
            // set_config. On success at the outermost level, COMMIT clears it. Only a nested
            // success inherits our value, so hand the outer scope its own list back.
            if ($previous !== null) {
                $this->set((string) $previous->ids, (string) $previous->sub);
            }

            return $result;
        });
    }

    /** app.sub: the account the scope runs for (account-level audit rows are readable by it only). */
    private function set(string $workspaceIds, string $sub): void
    {
        $this->db->select("select set_config('app.workspace_ids', ?, true), set_config('app.sub', ?, true)", [$workspaceIds, $sub]);
    }
}

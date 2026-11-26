<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Infrastructure;

use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;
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

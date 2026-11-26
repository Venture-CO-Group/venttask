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
        return $this->db->transaction(function () use ($context, $callback): mixed {
            $previous = (string) ($this->db->selectOne("select current_setting('app.workspace_ids', true) as v")->v ?? '');
            $this->set('{'.implode(',', $context->workspaceIds).'}');

            try {
                return $callback();
            } finally {
                // Inside an outer transaction (nested scope, tests) SET LOCAL would outlive us.
                $this->set($previous);
            }
        });
    }

    private function set(string $value): void
    {
        $this->db->select("select set_config('app.workspace_ids', ?, true)", [$value]);
    }
}

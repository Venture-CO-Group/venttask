<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use Closure;

/**
 * Runs $callback in the person's own, cross-workspace scope — every workspace they belong to,
 * computed on the server (rule 1). For what is personal across workspaces (My Day), even when the
 * request itself is scoped to one workspace.
 */
final class AsPerson
{
    public function __construct(
        private readonly WorkspaceContextResolver $contexts,
        private readonly WorkspaceScope $scope,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(string $sub, Closure $callback): mixed
    {
        return $this->scope->run($this->contexts->personal($sub), $callback);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;

/**
 * Runs $callback in a workspace's scope as one of its members — or not at all (null) when the
 * person is not a member. Membership is computed on the server (rule 1); for callers outside a
 * workspace route, e.g. realtime channel authorization.
 */
final class AsMember
{
    public function __construct(
        private readonly WorkspaceContextResolver $contexts,
        private readonly WorkspaceScope $scope,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(WorkspaceContext): T  $callback
     * @return T|null
     */
    public function run(string $sub, string $workspaceId, Closure $callback): mixed
    {
        $context = $this->contexts->forWorkspaceId($sub, $workspaceId);

        return $context === null ? null : $this->scope->run($context, fn () => $callback($context));
    }
}

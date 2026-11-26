<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Tenancy\Application\Actions\ResyncMembershipsIfStale;
use App\Modules\Tenancy\Application\Queries\WorkspaceContextResolver;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Personal, cross-workspace routes (My Day, Inbox, switcher): every active membership, server-computed. */
final class ScopeToMyWorkspaces
{
    use RunsRequestInScope;

    public function __construct(
        private readonly WorkspaceContextResolver $resolver,
        private readonly WorkspaceScope $scope,
        private readonly ResyncMembershipsIfStale $resync,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $sub = (string) $request->user()?->getAuthIdentifier();
        $this->resync->handle($sub);

        return $this->runInScope($this->scope, $this->resolver->personal($sub), $request, $next);
    }
}

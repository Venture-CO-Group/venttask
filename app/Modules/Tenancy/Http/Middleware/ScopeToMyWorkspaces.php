<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Tenancy\Application\Queries\WorkspaceContextResolver;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Personal, cross-workspace routes (My Day, Inbox, switcher): every active membership, server-computed. */
final class ScopeToMyWorkspaces
{
    public function __construct(
        private readonly WorkspaceContextResolver $resolver,
        private readonly WorkspaceScope $scope,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $context = $this->resolver->personal((string) $request->user()?->getAuthIdentifier());
        app()->instance(WorkspaceContext::class, $context);

        return $this->scope->run($context, fn (): Response => $next($request));
    }
}

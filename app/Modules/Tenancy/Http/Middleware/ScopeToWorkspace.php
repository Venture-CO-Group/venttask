<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Tenancy\Application\Queries\WorkspaceContextResolver;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\WorkspaceOpened;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /w/{slug}/…: the workspace comes from the URL only (no session state, so two tabs can sit in
 * two workspaces). Not a member, or no such workspace → 404, never 403.
 */
final class ScopeToWorkspace
{
    public function __construct(
        private readonly WorkspaceContextResolver $resolver,
        private readonly WorkspaceScope $scope,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $sub = (string) $request->user()?->getAuthIdentifier();
        $slug = $request->route('slug');

        $context = is_string($slug) && $sub !== '' ? $this->resolver->forWorkspace($sub, $slug) : null;
        abort_if($context === null, 404);

        app()->instance(WorkspaceContext::class, $context);
        event(new WorkspaceOpened($sub, (string) $context->workspaceId));

        return $this->scope->run($context, fn (): Response => $next($request));
    }
}

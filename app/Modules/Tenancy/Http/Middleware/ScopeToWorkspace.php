<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Tenancy\Application\Actions\ResyncMembershipsIfStale;
use App\Modules\Tenancy\Application\Queries\WorkspaceContextResolver;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\WorkspaceOpened;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /w/{slug}/…: the workspace comes from the URL only (no session state, so two tabs can sit in
 * two workspaces). Not a member, or no such workspace → 404, never 403.
 */
final class ScopeToWorkspace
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
        $slug = $request->route('slug');
        abort_if($sub === '' || ! is_string($slug), 404);

        $this->resync->handle($sub);
        $context = $this->resolver->forWorkspace($sub, $slug);
        abort_if($context === null, 404);

        event(new WorkspaceOpened($sub, (string) $context->workspaceId));

        return $this->runInScope($this->scope, $context, $request, $next);
    }
}

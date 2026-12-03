<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Tenancy\Application\Actions\ResyncMembershipsIfStale;
use App\Modules\Tenancy\Application\Queries\WorkspaceContextResolver;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /w/{slug}/… for the one action that touches two workspaces on purpose (ADR-0026: a task copied
 * into another workspace). The workspace still comes from the URL only and a non-member gets 404,
 * as with ScopeToWorkspace — but no transaction is opened around the request: the Action runs its
 * phases itself, each in its own scope and its own transaction (the source's, then the target's),
 * so no transaction ever holds both. The resolved context travels as the request attribute
 * WorkspaceContext::class; nothing is bound in the container (no query runs scoped by accident).
 *
 * Only the routes listed in PHASED_ROUTES may use it (TenantIsolationTest).
 */
final class ScopeToWorkspaceInPhases
{
    /** The route names allowed to run in phases. */
    public const PHASED_ROUTES = ['tasks.copy-to-workspace'];

    public function __construct(
        private readonly WorkspaceContextResolver $resolver,
        private readonly ResyncMembershipsIfStale $resync,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $sub = (string) $request->user()?->getAuthIdentifier();
        $slug = $request->route('slug');
        abort_if($sub === '' || ! is_string($slug), 404);
        abort_unless(in_array($request->route()?->getName(), self::PHASED_ROUTES, true), 404);

        $this->resync->handle($sub);
        $context = $this->resolver->forWorkspace($sub, $slug);
        abort_if($context === null, 404);
        $request->attributes->set(WorkspaceContext::class, $context);

        return $next($request);
    }
}

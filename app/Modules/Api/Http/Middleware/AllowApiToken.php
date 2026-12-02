<?php

declare(strict_types=1);

namespace App\Modules\Api\Http\Middleware;

use App\Modules\Api\Domain\ApiTokenRejected;
use App\Modules\Api\Domain\AuthenticatedKey;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-0020: the `api.token` mark — a route that a personal API key may call. AuthenticateApiToken reads
 * the route's middleware list and answers 404 to a key on any unmarked route.
 *
 * It runs after ScopeToWorkspace, so it is also the last check for a key request (security review S1):
 * the scope the server computed — after its own resync with ventSSO — must be the key's workspace, with
 * a role that may hold a key. Anything else (the membership changed in between) is 401.
 */
final class AllowApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);
        if ($key instanceof AuthenticatedKey) {
            $context = app()->bound(WorkspaceContext::class) ? app(WorkspaceContext::class) : null;
            if (! $context instanceof WorkspaceContext || $context->workspaceId !== $key->workspaceId || $context->sub !== $key->ownerSub
                || ! in_array($context->role, ['owner', 'admin', 'member'], true)) {
                throw new ApiTokenRejected;
            }
        }

        return $next($request);
    }
}

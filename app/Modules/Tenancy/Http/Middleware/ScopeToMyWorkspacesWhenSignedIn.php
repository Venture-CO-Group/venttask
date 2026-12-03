<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * M8.0: the invitation pages (/invite/{token}, /join/{token}) are open to a signed-out invitee too.
 * Signed in, they run in the personal scope exactly as before; signed out, in no workspace scope at
 * all — the page then reads only through the token lookups (SECURITY DEFINER, by hash).
 */
final class ScopeToMyWorkspacesWhenSignedIn
{
    public function __construct(private readonly ScopeToMyWorkspaces $scope) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $request->user() === null ? $next($request) : $this->scope->handle($request, $next);
    }
}

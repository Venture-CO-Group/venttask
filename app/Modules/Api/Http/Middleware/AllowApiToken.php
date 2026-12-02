<?php

declare(strict_types=1);

namespace App\Modules\Api\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-0020: the `api.token` mark — a route that a personal API key may call. It does nothing itself:
 * AuthenticateApiToken reads the route's middleware list and answers 404 to a key on any unmarked route.
 */
final class AllowApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}

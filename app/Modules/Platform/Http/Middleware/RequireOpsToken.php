<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards operational endpoints with a static bearer token until ventSSO
 * machine tokens are wired (M0.3). No token configured = locked.
 */
final class RequireOpsToken
{
    /** Shorter configured tokens are treated as "not configured": the endpoint stays locked. */
    private const MIN_TOKEN_LENGTH = 32;

    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('venttask.ops.integrations_token');
        $given = $request->bearerToken();

        if (! is_string($expected) || strlen($expected) < self::MIN_TOKEN_LENGTH || ! is_string($given)
            || ! hash_equals(hash('sha256', $expected), hash('sha256', $given))) {
            return new JsonResponse([
                'message' => 'Unauthenticated.',
                'errors' => (object) [],
                'code' => 'unauthenticated',
            ], Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer']);
        }

        return $next($request);
    }
}

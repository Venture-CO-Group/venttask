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
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('venttask.ops.integrations_token');
        $given = $request->bearerToken();

        if (! is_string($expected) || $expected === '' || ! is_string($given) || ! hash_equals($expected, $given)) {
            return new JsonResponse([
                'message' => 'Unauthenticated.',
                'errors' => (object) [],
                'code' => 'unauthenticated',
            ], Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer']);
        }

        return $next($request);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Platform\Domain\Contracts\ServiceTokens;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * `service.token:<scope>` — the internal API (spec 17) for other Venture services: a ventSSO service
 * token with the scope. No verifier configured → 404 (the API does not exist); a missing or
 * invalid token → 401; a token without the scope → 403.
 */
final class RequireServiceToken
{
    public function __construct(private readonly ServiceTokens $tokens) {}

    public function handle(Request $request, Closure $next, string $scope): Response
    {
        if (! $this->tokens->enabled()) {
            return self::error(404, 'not_found', 'Not found.');
        }
        $bearer = (string) $request->bearerToken();
        $caller = $bearer === '' ? null : $this->tokens->caller($bearer);
        if ($caller === null) {
            return self::error(401, 'unauthenticated', 'A valid service token is required.');
        }
        // M5 security review S3: only the named services (ventHub), whatever scope another one holds.
        if (! in_array($caller->clientId, (array) config('venttask.internal_api.clients', []), true) || ! $caller->can($scope)) {
            return self::error(403, 'insufficient_scope', "The token lacks the {$scope} scope.");
        }
        // Who read what about whom: ids only.
        Log::info('internal_api_read', ['event' => 'internal_api_read', 'client_id' => $caller->clientId, 'route' => $request->route()?->getName(), 'sub' => $request->route('sub')]);

        return $next($request);
    }

    private static function error(int $status, string $code, string $message): JsonResponse
    {
        return new JsonResponse(['message' => $message, 'errors' => (object) [], 'code' => $code], $status);
    }
}

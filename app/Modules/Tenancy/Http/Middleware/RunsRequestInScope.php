<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared by the scope middlewares: the request runs in one transaction with the scope set.
 * The router turns exceptions into responses before they reach us, so a response that carries
 * an exception (or a 5xx) must still roll the transaction back — no half-written requests.
 */
trait RunsRequestInScope
{
    private function runInScope(WorkspaceScope $scope, WorkspaceContext $context, Request $request, Closure $next): Response
    {
        app()->instance(WorkspaceContext::class, $context);

        try {
            return $scope->run($context, function () use ($request, $next): Response {
                $response = $next($request);

                if (($response->exception ?? null) !== null || $response->getStatusCode() >= 500) {
                    throw new RequestFailedInScope($response);
                }

                return $response;
            });
        } catch (RequestFailedInScope $failed) {
            return $failed->response;
        }
    }
}

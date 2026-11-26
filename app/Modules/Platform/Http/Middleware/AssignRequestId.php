<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Platform\Domain\RequestId;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * One server-made request id per request (a ULID): logged, written to the audit trail, echoed.
 * A caller's well-formed X-Request-Id is only logged next to it as client_request_id, so a client
 * cannot make its request look like another one in the audit trail.
 */
final class AssignRequestId
{
    public function __construct(private readonly RequestId $requestId) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->requestId->set((string) Str::ulid());

        $incoming = (string) $request->header('X-Request-Id', '');
        Log::withContext(array_filter([
            'request_id' => $this->requestId->current(),
            'client_request_id' => RequestId::isWellFormed($incoming) ? $incoming : null,
        ]));

        $response = $next($request);
        $response->headers->set('X-Request-Id', $this->requestId->current());

        return $response;
    }
}

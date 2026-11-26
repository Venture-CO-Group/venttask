<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Platform\Domain\RequestId;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** One request id per request: taken from a well-formed X-Request-Id, else generated; logged and echoed. */
final class AssignRequestId
{
    public function __construct(private readonly RequestId $requestId) {}

    public function handle(Request $request, Closure $next): Response
    {
        $incoming = (string) $request->header('X-Request-Id', '');
        if (RequestId::isWellFormed($incoming)) {
            $this->requestId->set($incoming);
        } else {
            $this->requestId->set((string) Str::ulid());
        }

        Log::withContext(['request_id' => $this->requestId->current()]);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $this->requestId->current());

        return $response;
    }
}

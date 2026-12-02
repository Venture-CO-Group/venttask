<?php

declare(strict_types=1);

namespace App\Modules\Api\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;

/**
 * ADR-0020: CSRF protects a browser's ambient credentials (the session cookie). A key request has
 * none — its cookies are dropped and the key travels in a header a page on another origin cannot
 * set — so the check steps aside for it, and for nothing else.
 */
final class ValidateCsrfTokenUnlessApiKey extends ValidateCsrfToken
{
    public function handle($request, Closure $next): mixed
    {
        if ($request instanceof Request && AuthenticateApiToken::isKeyRequest($request)) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}

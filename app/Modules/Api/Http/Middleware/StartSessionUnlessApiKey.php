<?php

declare(strict_types=1);

namespace App\Modules\Api\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;

/** ADR-0020: a key request opens no session and sets no session cookie. */
final class StartSessionUnlessApiKey extends StartSession
{
    public function handle($request, Closure $next): Response
    {
        if ($request instanceof Request && AuthenticateApiToken::isKeyRequest($request)) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}

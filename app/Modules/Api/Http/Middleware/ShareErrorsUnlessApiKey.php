<?php

declare(strict_types=1);

namespace App\Modules\Api\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/** ADR-0020: a key request has no session to share errors from. */
final class ShareErrorsUnlessApiKey extends ShareErrorsFromSession
{
    public function handle($request, Closure $next): mixed
    {
        if ($request instanceof Request && AuthenticateApiToken::isKeyRequest($request)) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}

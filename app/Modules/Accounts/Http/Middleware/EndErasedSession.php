<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Middleware;

use App\Modules\Accounts\Domain\Models\UserProfile;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** spec 18 (H33): a session still open for an account ventSSO erased ends at its next request. */
final class EndErasedSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof UserProfile && $user->getAttribute('erased_at') !== null) {
            Auth::logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
            // Whatever runs after (the route's auth may already have passed): signed out now.
            throw new AuthenticationException;
        }

        return $next($request);
    }
}

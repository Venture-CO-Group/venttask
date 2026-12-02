<?php

declare(strict_types=1);

namespace App\Modules\Api\Http\Middleware;

use App\Modules\Api\Application\Actions\AuthenticateBearer;
use App\Modules\Api\Domain\ApiTokenRejected;
use App\Modules\Api\Domain\AuthenticatedKey;
use App\Modules\Platform\Domain\ResourceNotFound;
use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-0020: the first middleware of the `web` group. A request with `Authorization: Bearer …` is a
 * key request — it runs with no session, no cookie and no CSRF (StartSession, ShareErrorsFromSession
 * and ValidateCsrfToken step aside for it) and acts as the key's owner on the `api_token` guard, with
 * their live role (ScopeToWorkspace computes the scope as for any request, rule 1).
 *
 * Only routes marked `api.token` take a key; anything else answers 404 — so a key never reaches key
 * management, the account, settings, exports or the workspace's deletion. Every other request passes
 * through untouched.
 */
final class AuthenticateApiToken
{
    public const ATTRIBUTE = 'venttask.api_token';

    public function __construct(
        private readonly AuthenticateBearer $authenticate,
        private readonly AuthManager $auth,
    ) {}

    public static function isKeyRequest(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) instanceof AuthenticatedKey;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->headers->get('Authorization', '');
        // Owner decision 2026-12-02 (H76 (9)): only a `vtk_` value makes a key request; any other Bearer
        // value is left untouched — no key path, the request goes on as it would without it.
        // Decided loosely (anything that starts like a key, in any case, with extra words or a second
        // header joined in), checked strictly: such a request never falls back to the session — a value
        // that is not exactly one well-formed key is refused with 401 (security re-review M1).
        if (preg_match('/^\s*bearer\s+vtk_/i', $header) !== 1) {
            return $next($request);
        }
        $token = preg_match('/^\s*bearer\s+(vtk_[0-9A-Za-z]+)\s*$/i', $header, $match) === 1 ? $match[1] : 'malformed';

        // A key request carries no session: a cookie sent along is ignored, whatever it holds.
        $request->cookies->replace([]);
        $request->headers->remove('Cookie');
        $request->attributes->set(self::ATTRIBUTE, false); // key mode, not yet authenticated
        // A script (curl sends Accept: */*) always gets the JSON error format { message, errors, code },
        // never a redirect into a session or an HTML error page (review S1).
        $request->headers->set('Accept', 'application/json');

        $route = $request->route();
        if (! $route instanceof Route || ! in_array('api.token', $route->gatherMiddleware(), true)) {
            throw new ResourceNotFound;
        }
        $slug = $route->parameter('slug');
        $key = $this->authenticate->handle($token, is_string($slug) ? $slug : '', $request->getMethod(), (string) $request->ip());

        $user = $this->auth->createUserProvider('profiles')?->retrieveById($key->ownerSub);
        if ($user === null || (method_exists($user, 'getAttribute') && $user->getAttribute('erased_at') !== null)) {
            throw new ApiTokenRejected;
        }

        $request->attributes->set(self::ATTRIBUTE, $key);
        // Every log line of this request names the key that acted (its id); the audit rows of the request
        // carry the same request_id, so a leaked key's actions can be told apart (security review S3).
        Log::withContext(['api_token_id' => $key->id]);
        $previous = $this->auth->getDefaultDriver();
        $guard = $this->auth->guard('api_token');
        $guard->setUser($user);
        $this->auth->shouldUse('api_token');
        try {
            return $next($request);
        } finally {
            // Nothing of the key outlives the request (long-running workers, tests).
            $this->auth->shouldUse($previous);
            $this->auth->forgetGuards();
        }
    }
}

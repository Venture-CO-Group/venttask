<?php

declare(strict_types=1);

use App\Http\Middleware\ConvertEmptyStringsToNullExceptRichText;
use App\Http\Middleware\HandleInertiaRequests;
use App\Modules\Accounts\Http\Middleware\EndErasedSession;
use App\Modules\Api\Http\Middleware\AuthenticateApiToken;
use App\Modules\Api\Http\Middleware\ShareErrorsUnlessApiKey;
use App\Modules\Api\Http\Middleware\StartSessionUnlessApiKey;
use App\Modules\Api\Http\Middleware\ValidateCsrfTokenUnlessApiKey;
use App\Modules\Localization\Domain\SupportedLocale;
use App\Modules\Localization\Http\Middleware\SetLocale;
use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use App\Modules\Platform\Domain\Contracts\HasErrorContext;
use App\Modules\Platform\Domain\RequestId;
use App\Modules\Platform\Http\Middleware\AssignRequestId;
use App\Modules\Platform\Http\Middleware\Idempotent;
use App\Modules\Platform\Http\Middleware\SecurityHeaders;
use App\Modules\Platform\Http\Middleware\ThrottleRequests;
use App\Modules\Tenancy\Http\Middleware\ScopeToMyWorkspaces;
use App\Modules\Tenancy\Http\Middleware\ScopeToMyWorkspacesWhenSignedIn;
use App\Modules\Tenancy\Http\Middleware\ScopeToWorkspace;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            EndErasedSession::class,
            SetLocale::class,
            HandleInertiaRequests::class,
        ], prepend: [
            // M7.6 (ADR-0020): a Bearer `vtk_…` key — checked first, on `api.token` routes only (else 404).
            AuthenticateApiToken::class,
        ], replace: [
            // …and such a request runs with no session, no session cookie and no CSRF check.
            StartSession::class => StartSessionUnlessApiKey::class,
            ShareErrorsFromSession::class => ShareErrorsUnlessApiKey::class,
            ValidateCsrfToken::class => ValidateCsrfTokenUnlessApiKey::class,
        ]);

        $middleware->prepend(AssignRequestId::class);
        // The liveness probe (/up, Platform routes) stays up in maintenance mode, as Laravel's `health:` did.
        $middleware->preventRequestsDuringMaintenance(except: ['/up']);
        // `throttle:N,M` limits, raised by VENTTASK_THROTTLE_MULTIPLIER in the local environment only (e2e).
        $middleware->alias(['throttle' => ThrottleRequests::class]);
        // HUMAN-QUEUE H32: CSP, HSTS and the hardening headers on every answer (pages, API, offline page,
        // errors too) — outermost, so an answer rendered from an exception gets them as well.
        $middleware->prepend(SecurityHeaders::class);

        // Rich text (Tiptap JSON) is kept as typed: a text node " " trimmed to "" (or null) is a broken document.
        $middleware->trimStrings(except: ConvertEmptyStringsToNullExceptRichText::RICH_TEXT);
        $middleware->replace(ConvertEmptyStringsToNull::class, ConvertEmptyStringsToNullExceptRichText::class);

        // Each entry lands right before SubstituteBindings, in this order: Idempotent claims its key
        // outside the scope transaction (its rows commit on their own), then the scopes, then
        // route-model bindings — inside the workspace scope (RLS set), never before it.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: Idempotent::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: ScopeToWorkspace::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: ScopeToMyWorkspaces::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: ScopeToMyWorkspacesWhenSignedIn::class);

        // Only APP_URL's host (and subdomains) may build absolute URLs such as url.intended.
        $middleware->trustHosts();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // ADR-0010: the Asana token is never flashed back to a form or kept with a validation error.
        $exceptions->dontFlash(['token', 'password', 'password_confirmation', 'current_password']);
        // Project error format { message, errors, code } for API and ops callers, Accept header or not.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request): ?JsonResponse {
            if (! $request->expectsJson() && ! $request->is('api/*', 'up/*')) {
                return null;
            }

            return new JsonResponse([
                'message' => 'Too Many Attempts.',
                'errors' => (object) [],
                'code' => 'too_many_requests',
            ], $e->getStatusCode(), $e->getHeaders());
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request): ?JsonResponse {
            if (! $e instanceof HasErrorCode || (! $request->expectsJson() && ! $request->is('api/*'))) {
                return null;
            }

            return new JsonResponse([
                ...($e instanceof HasErrorContext ? $e->errorContext() : []),
                'message' => $e->getMessage(),
                'errors' => (object) [],
                'code' => $e->errorCode(),
            ], $e->getStatusCode(), $e->getHeaders());
        });

        $exceptions->render(function (ValidationException $e, Request $request): ?JsonResponse {
            if (! $request->expectsJson()) {
                return null;
            }

            return new JsonResponse([
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
                'code' => $e instanceof HasErrorCode ? $e->errorCode() : 'validation_failed',
            ], $e->status);
        });

        // M5.5 (Figma 121:10462): a page a browser asked for fails with the app's own page, in the
        // reader's language — never Laravel's English one. Another workspace's resource stays 404.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            $status = $response->getStatusCode();
            if ($request->expectsJson() || $request->is('api/*', 'up/*', 'broadcasting/*') || ! in_array($status, [403, 404, 429, 500, 503], true) || $request->method() !== 'GET') {
                return $response;
            }
            if ($status === 500 && config('app.debug')) {
                return $response; // the developer's error page while developing
            }
            // An address no route knows never ran the web middleware: speak the browser's language.
            if ($request->route() === null) {
                app()->setLocale(SupportedLocale::fromBrowser($request->header('Accept-Language'))->value);
            }

            return Inertia::render('Errors/Status', [
                'status' => $status,
                'reference' => app(RequestId::class)->current(),
            ])->toResponse($request)->setStatusCode($status);
        });
    })->create();

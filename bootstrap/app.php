<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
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
    })->create();

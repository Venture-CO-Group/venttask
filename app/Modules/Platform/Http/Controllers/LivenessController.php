<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * GET /up — cheap liveness for deploy.sh and the container healthchecks: no
 * dependency checks, 200 while the process answers. Unified Venture health format.
 */
final class LivenessController
{
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['status' => 'pass'], 200, [
            'Content-Type' => 'application/health+json',
            'Cache-Control' => 'no-store',
        ]);
    }
}

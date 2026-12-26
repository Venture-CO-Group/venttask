<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use App\Modules\Platform\Application\Queries\HealthDocumentQuery;
use Illuminate\Http\JsonResponse;

/** GET /health — 200 for pass/warn, 503 for fail; application/health+json, never cached downstream. */
final class HealthController
{
    public function __invoke(HealthDocumentQuery $query): JsonResponse
    {
        $document = $query();

        return new JsonResponse($document, $document['status'] === 'fail' ? 503 : 200, [
            'Content-Type' => 'application/health+json',
            'Cache-Control' => 'no-store',
        ]);
    }
}

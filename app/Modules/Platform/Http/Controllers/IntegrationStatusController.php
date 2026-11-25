<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use App\Modules\Platform\Application\Queries\IntegrationStatusQuery;
use Illuminate\Http\JsonResponse;

final class IntegrationStatusController
{
    public function __invoke(IntegrationStatusQuery $query): JsonResponse
    {
        return new JsonResponse(
            ['integrations' => $query->handle()],
            headers: ['Cache-Control' => 'no-store, private'],
        );
    }
}

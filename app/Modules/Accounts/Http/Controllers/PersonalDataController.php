<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Application\Queries\PersonalDataExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /me/export — everything ventTask holds about me, as one JSON file (spec 18, H33). */
final class PersonalDataController
{
    public function __invoke(Request $request, PersonalDataExport $export): JsonResponse
    {
        $sub = (string) $request->user()?->getAuthIdentifier();

        return new JsonResponse($export->for($sub), 200, [
            'Content-Disposition' => 'attachment; filename="venttask-my-data-'.now()->toDateString().'.json"',
            'Cache-Control' => 'no-store, private',
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Projects\Application\Actions\SaveViewPreferences;
use App\Modules\Projects\Http\Requests\ViewPreferencesRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;

final class ViewPreferencesController
{
    public function show(string $slug, string $project, WorkspaceContext $context, SaveViewPreferences $preferences): JsonResponse
    {
        return new JsonResponse(['data' => (object) $preferences->get($context, $project)]);
    }

    public function update(ViewPreferencesRequest $request, string $slug, string $project, WorkspaceContext $context, SaveViewPreferences $preferences): JsonResponse
    {
        return new JsonResponse(['data' => (object) $preferences->handle($context, $project, $request->validated())]);
    }
}

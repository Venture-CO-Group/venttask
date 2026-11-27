<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Follow / stop following a task one can see (spec 8.1). */
final class FollowController
{
    public function __invoke(Request $request, string $slug, string $task, WorkspaceContext $context, TaskAccess $access, Followers $followers): JsonResponse
    {
        if ($access->roleForId($context, $task) === null) {
            throw new ResourceNotFound;
        }
        $on = $request->isMethod('PUT');
        $on ? $followers->add($context, $task, [$context->sub]) : $followers->remove($context, $task, $context->sub);

        return new JsonResponse(['data' => ['following' => $on]]);
    }
}

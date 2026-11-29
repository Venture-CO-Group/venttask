<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Tasks\Application\Queries\TaskCards;
use App\Modules\Tasks\Http\Requests\TaskRefsRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;

/** M6.2 T9 (Figma 139:20343): the live chips of task links — restricted ones say nothing. */
final class TaskRefController
{
    public function __invoke(TaskRefsRequest $request, string $slug, WorkspaceContext $context, TaskCards $cards): JsonResponse
    {
        return response()->json(['data' => $cards->of($context, $request->ids())]);
    }
}

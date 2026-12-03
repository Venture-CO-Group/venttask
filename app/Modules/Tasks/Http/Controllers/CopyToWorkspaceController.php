<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Tasks\Application\Actions\CopyTaskToWorkspace;
use App\Modules\Tasks\Http\Requests\CopyToWorkspaceRequest;
use Illuminate\Http\JsonResponse;

/** M7.13 (ADR-0026): copy a task into another of the person's workspaces (the Action runs the phases). */
final class CopyToWorkspaceController
{
    public function __invoke(CopyToWorkspaceRequest $request, string $slug, string $task, CopyTaskToWorkspace $copy): JsonResponse
    {
        $result = $copy->handle(
            $request->source(),
            $task,
            (string) $request->validated('workspace_id'),
            $request->validated('project_id'),
            $request->validated('section_id'),
            $request->options(),
        );

        return new JsonResponse($result, 201, ['Cache-Control' => 'no-store, private']);
    }
}

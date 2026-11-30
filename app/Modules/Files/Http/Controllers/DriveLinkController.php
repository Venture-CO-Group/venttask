<?php

declare(strict_types=1);

namespace App\Modules\Files\Http\Controllers;

use App\Modules\Files\Application\Actions\DriveLinks;
use App\Modules\Files\Application\Queries\TaskDriveLinks;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M6.8 G1: Drive links on a task (Figma 146:24601). Thin: the rules live in DriveLinks. */
final class DriveLinkController
{
    public function store(Request $request, string $slug, string $task, WorkspaceContext $context, DriveLinks $links, TaskDriveLinks $list): JsonResponse
    {
        $links->link($context, $task, ['ids' => $request->input('ids')]);

        return new JsonResponse(['data' => $list->handle($context, $task)], 201);
    }

    public function destroy(string $slug, string $link, WorkspaceContext $context, DriveLinks $links): JsonResponse
    {
        $undo = $links->remove($context, $link);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}

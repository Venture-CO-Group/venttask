<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Actions\StatusUpdates;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\StatusHistory;
use App\Modules\Projects\Http\Requests\StatusUpdateRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M6.3 N6 (Figma 140:21393): a project's status updates — history, post, edit, delete (Undo). */
final class StatusUpdateController
{
    public function index(string $slug, string $project, WorkspaceContext $context, StatusHistory $history): JsonResponse
    {
        return new JsonResponse($history->for($context, $project), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function store(Request $request, string $slug, string $project, WorkspaceContext $context, StatusUpdates $updates, ProjectAccess $access): JsonResponse
    {
        if ($access->roleFor($context, $project) === null) {
            throw new ResourceNotFound; // before any validation: an invisible project never answers 422
        }
        $input = $request->validate(StatusUpdateRequest::shape(creating: true));

        // The whole document (validated() keeps only body.type); the action checks it against the allowlist.
        try {
            return new JsonResponse(['data' => $updates->post($context, $project, (string) $input['status'], (array) $request->input('body'))], 201);
        } catch (InvalidRichText $e) {
            throw $e->toValidation('body');
        }
    }

    public function update(StatusUpdateRequest $request, string $slug, string $update, WorkspaceContext $context, StatusUpdates $updates): JsonResponse
    {
        $valid = $request->validated();
        $changes = array_filter(['status' => $valid['status'] ?? null, 'body' => isset($valid['body']) ? (array) $request->input('body') : null], fn ($v): bool => $v !== null);

        try {
            return new JsonResponse(['data' => $updates->edit($context, $update, $changes)]);
        } catch (InvalidRichText $e) {
            throw $e->toValidation('body');
        }
    }

    public function destroy(string $slug, string $update, WorkspaceContext $context, StatusUpdates $updates): JsonResponse
    {
        $undo = $updates->delete($context, $update);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}

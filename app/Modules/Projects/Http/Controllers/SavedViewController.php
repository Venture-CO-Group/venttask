<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Actions\SavedViews;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\SavedViewData;
use App\Modules\Projects\Http\Requests\SavedViewRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * M7.3 (Figma 167:26610): a project's saved views. Visibility is asked before the body is
 * validated or If-Match is read: an unseen project or view is 404, whatever was sent.
 */
final class SavedViewController
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function index(string $slug, string $project, WorkspaceContext $context, SavedViewData $views): JsonResponse
    {
        return new JsonResponse($views->list($context, $project), 200, self::NO_STORE);
    }

    public function store(Request $request, string $slug, string $project, WorkspaceContext $context, ProjectAccess $access, SavedViews $views): JsonResponse
    {
        if ($access->roleFor($context, $project) === null) {
            throw new ResourceNotFound;
        }
        /** @var array{name: string, view_type: string, config: array<string, mixed>, shared?: bool} $input */
        $input = $request->validate(SavedViewRequest::creating());
        $view = $views->create($context, $project, $input);

        return new JsonResponse(['data' => $view], 201, ['ETag' => '"'.$view['version'].'"']);
    }

    public function show(string $slug, string $view, WorkspaceContext $context, SavedViewData $views): JsonResponse
    {
        [$row, $role] = $views->find($context, $view);

        return new JsonResponse(['data' => $views->present($context, $role, $row)], 200, [...self::NO_STORE, 'ETag' => '"'.(int) $row->version.'"']);
    }

    public function update(Request $request, string $slug, string $view, WorkspaceContext $context, SavedViewData $data, SavedViews $views): JsonResponse
    {
        [$row, $role] = $data->find($context, $view);
        if (! SavedViewData::canEdit($context, $role, $row)) {
            // Before If-Match and validation: a read-only view says so first. The deciding check runs
            // again in the action, on the locked row (SavedViews::update).
            throw new Forbidden;
        }
        /** @var array{name?: string, view_type?: string, config?: array<string, mixed>, after_id?: string|null, before_id?: string|null} $changes */
        $changes = $request->validate(SavedViewRequest::updating((string) $row->view_type));
        $updated = $views->update($context, $view, IfMatchRequired::versionFrom($request->header('If-Match')), $changes);

        return new JsonResponse(['data' => $updated], 200, ['ETag' => '"'.$updated['version'].'"']);
    }

    public function destroy(string $slug, string $view, WorkspaceContext $context, SavedViews $views): JsonResponse
    {
        $undo = $views->delete($context, $view);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}

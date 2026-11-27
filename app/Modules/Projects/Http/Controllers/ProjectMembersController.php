<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Projects\Application\Actions\ManageProjectMembers;
use App\Modules\Tenancy\Application\Queries\ProjectInvitations;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Project settings · Members (spec 5.2). Thin. */
final class ProjectMembersController
{
    public function index(WorkspaceContext $context, ManageProjectMembers $members, ProjectInvitations $invitations, string $slug, string $project): JsonResponse
    {
        return new JsonResponse(['data' => $members->list($context, $project), 'invitations' => $invitations->forProject($project)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function update(Request $request, WorkspaceContext $context, ManageProjectMembers $members, string $slug, string $project, string $sub): JsonResponse
    {
        // The action validates the role after it found the project: a hidden project is 404, never 422.
        $role = $request->input('role');
        $members->set($context, $project, $sub, is_string($role) ? $role : '');

        return new JsonResponse(['data' => ['sub' => $sub]]);
    }

    public function destroy(WorkspaceContext $context, ManageProjectMembers $members, string $slug, string $project, string $sub): JsonResponse
    {
        $undo = $members->remove($context, $project, $sub);

        return new JsonResponse(['data' => ['sub' => $sub], 'undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}

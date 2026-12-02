<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Actions\DeleteWorkspace;
use App\Modules\Tenancy\Application\Actions\RestoreWorkspace;
use App\Modules\Tenancy\Application\Queries\DeletedWorkspaces;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use App\Modules\Tenancy\Domain\WorkspaceLimitReached;
use App\Modules\Tenancy\Http\Requests\DeleteWorkspaceRequest;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * M6.12 (spec 5.1, 18): Settings · General with the owner's Danger zone (Figma 116:8766), the
 * deletion itself, and — outside every workspace — the owner's deleted workspaces (export, restore).
 */
final class WorkspaceDeletionController
{
    /** Settings · General: everyone but a guest (a guest has no workspace settings: 404). */
    public function page(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound;
        }

        return Inertia::render('Settings/General', [
            'workspace' => $summary->handle($context) ?? abort(404),
            'retentionDays' => DeletedWorkspaces::DAYS,
        ]);
    }

    public function destroy(DeleteWorkspaceRequest $request, WorkspaceContext $context, DeleteWorkspace $delete): JsonResponse
    {
        $result = $delete->handle($context, (string) ($request->validated('name') ?? ''));

        return new JsonResponse(['data' => [...$result, 'redirect' => '/me/deleted-workspaces']]);
    }

    /**
     * The owner's deleted workspaces, from outside them (personal scope). Re-mirrors the stored ventSSO
     * membership data first (sign-in claim + webhooks, no live call; review B1): an owner whose removal
     * or demotion has reached ventTask no longer sees them.
     */
    public function deletedPage(WorkspaceContext $context, DeletedWorkspaces $deleted, MembershipMirror $mirror): Response
    {
        $mirror->syncFor($context->sub);

        return Inertia::render('Workspace/Deleted', [
            'deleted' => $deleted->ownedBy($context->sub),
            'retentionDays' => DeletedWorkspaces::DAYS,
            'maxFree' => WorkspaceLimitReached::FREE_WORKSPACES_PER_ACCOUNT,
        ]);
    }

    public function deleted(WorkspaceContext $context, DeletedWorkspaces $deleted, MembershipMirror $mirror): JsonResponse
    {
        $mirror->syncFor($context->sub);

        return new JsonResponse(['data' => $deleted->ownedBy($context->sub)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function restore(WorkspaceContext $context, RestoreWorkspace $restore, string $workspace): JsonResponse
    {
        return new JsonResponse(['data' => $restore->handle($context->sub, $workspace)]);
    }
}

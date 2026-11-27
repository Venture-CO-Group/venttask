<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Tenancy\Application\Actions\Invitations;
use App\Modules\Tenancy\Application\Actions\InviteLinks;
use App\Modules\Tenancy\Application\Actions\ManageMembers;
use App\Modules\Tenancy\Application\Queries\MembersOverview;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Settings · Members API (spec 5.3–5.4). Thin: validation of shape here, rules in the actions. */
final class MembersController
{
    public function index(WorkspaceContext $context, MembersOverview $overview): JsonResponse
    {
        return new JsonResponse(['data' => $overview->handle($context)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function invite(Request $request, WorkspaceContext $context, Invitations $invitations): JsonResponse
    {
        $input = $request->validate([
            'emails' => ['required', 'array', 'min:1', 'max:'.Invitations::MAX_PER_REQUEST],
            'emails.*' => ['required', 'string', 'max:254'],
            'role' => ['required', 'string'],
            'locale' => ['nullable', 'string', 'in:en,hu,de,ru,es'],
            'note' => ['nullable', 'string', 'max:500'],
            'projects' => ['sometimes', 'array', 'max:50'],
            'projects.*.id' => ['required', 'string', 'size:26'],
            'projects.*.role' => ['required', 'string'],
        ]);

        return new JsonResponse(['data' => $invitations->invite(
            $context, array_values($input['emails']), (string) $input['role'], $input['locale'] ?? null, $input['note'] ?? null,
            array_values(array_map(fn (array $p): array => ['id' => (string) $p['id'], 'role' => (string) $p['role']], $input['projects'] ?? [])),
        )], 201);
    }

    public function resend(WorkspaceContext $context, Invitations $invitations, string $slug, string $invitation): JsonResponse
    {
        $invitations->resend($context, $invitation);

        return new JsonResponse(['data' => ['id' => $invitation]]);
    }

    public function revoke(WorkspaceContext $context, Invitations $invitations, string $slug, string $invitation): JsonResponse
    {
        $undo = $invitations->revoke($context, $invitation);

        return new JsonResponse(['data' => ['id' => $invitation], 'undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }

    public function role(Request $request, WorkspaceContext $context, ManageMembers $members, string $slug, string $sub): JsonResponse
    {
        // The action validates the role after it found the member: an unknown member is 404, never 422.
        $role = $request->input('role');
        $members->changeRole($context, $sub, is_string($role) ? $role : '');

        return new JsonResponse(['data' => ['sub' => $sub]]);
    }

    public function workload(WorkspaceContext $context, ManageMembers $members, string $slug, string $sub): JsonResponse
    {
        return new JsonResponse(['data' => $members->workload($context, $sub)]);
    }

    public function remove(Request $request, WorkspaceContext $context, ManageMembers $members, string $slug, string $sub): JsonResponse
    {
        $members->remove($context, $sub, $this->handover($request));

        return new JsonResponse(['data' => ['sub' => $sub]]);
    }

    public function leave(Request $request, WorkspaceContext $context, ManageMembers $members): JsonResponse
    {
        $members->leave($context, $this->handover($request));

        return new JsonResponse(['data' => ['left' => true]]);
    }

    public function transfer(Request $request, WorkspaceContext $context, ManageMembers $members): JsonResponse
    {
        $members->transferOwnership($context, (string) $request->validate(['to' => ['required', 'string', 'max:255']])['to']);

        return new JsonResponse(['data' => ['owner' => $request->input('to')]]);
    }

    public function renewLink(Request $request, WorkspaceContext $context, InviteLinks $links): JsonResponse
    {
        $input = $request->validate(['allowed_domain' => ['nullable', 'string', 'max:253']]);

        return new JsonResponse(['data' => $links->renew($context, $input['allowed_domain'] ?? null)], 201);
    }

    public function revokeLink(WorkspaceContext $context, InviteLinks $links): JsonResponse
    {
        $undo = $links->revoke($context);

        return new JsonResponse(['data' => ['active' => false], 'undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }

    /** @return array{mode: string, to?: string|null} */
    private function handover(Request $request): array
    {
        $input = $request->validate(['tasks' => ['nullable', 'string', 'in:reassign,unassign'], 'to' => ['nullable', 'string', 'max:255']]);

        return ['mode' => (string) ($input['tasks'] ?? ''), 'to' => $input['to'] ?? null];
    }
}

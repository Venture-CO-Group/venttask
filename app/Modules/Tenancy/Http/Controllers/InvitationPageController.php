<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Actions\Invitations;
use App\Modules\Tenancy\Application\Actions\InviteLinks;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Accept invitation (Figma 119:8841), join by link, and Settings · Members page. Thin. */
final class InvitationPageController
{
    public function byToken(Request $request, Invitations $invitations, ProfileNames $names, string $token): Response
    {
        $sub = (string) $request->user()?->getAuthIdentifier();

        return $this->page($invitations->byToken($sub, $token), $names);
    }

    public function byId(Request $request, Invitations $invitations, ProfileNames $names, string $invitation): Response
    {
        $sub = (string) $request->user()?->getAuthIdentifier();
        $mine = collect($invitations->mine($sub))->firstWhere('id', $invitation);

        return $this->page($mine === null ? null : [...$mine, 'for_me' => true], $names);
    }

    public function accept(Request $request, Invitations $invitations, string $invitation): JsonResponse
    {
        return new JsonResponse(['data' => $invitations->accept((string) $request->user()?->getAuthIdentifier(), $invitation)]);
    }

    public function decline(Request $request, Invitations $invitations, string $invitation): JsonResponse
    {
        $invitations->decline((string) $request->user()?->getAuthIdentifier(), $invitation);

        return new JsonResponse(['data' => ['declined' => true]]);
    }

    public function joinPage(InviteLinks $links, string $token): Response
    {
        return Inertia::render('Invite/Join', ['token' => $token, 'workspace' => $links->peek($token)]);
    }

    public function join(Request $request, InviteLinks $links, string $token): JsonResponse
    {
        return new JsonResponse(['data' => $links->join((string) $request->user()?->getAuthIdentifier(), $token)]);
    }

    public function members(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound; // guests have no members page (spec 5.1)
        }

        return Inertia::render('Settings/Members', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }

    /** @param  array<string, mixed>|null  $invitation */
    private function page(?array $invitation, ProfileNames $names): Response
    {
        if ($invitation !== null) {
            $by = (string) $invitation['invited_by'];
            $invitation['invited_by'] = ['sub' => $by, 'name' => $names->of([$by])[$by] ?? ''];
        }

        return Inertia::render('Invite/Accept', ['invitation' => $invitation]);
    }
}

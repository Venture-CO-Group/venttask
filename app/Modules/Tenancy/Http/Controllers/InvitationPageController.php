<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Accounts\Application\Queries\AccountSettings;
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

    /** spec 12 step 1 (Figma 119:8896, 119:8841): a new workspace — or the invitations waiting for me first. */
    public function createPage(Request $request, Invitations $invitations, ProfileNames $names, AccountSettings $settings): Response
    {
        $sub = (string) $request->user()?->getAuthIdentifier();
        $pending = array_values(array_filter($invitations->mine($sub), fn (array $i): bool => $i['state'] === 'pending'));
        $inviters = $names->of(array_values(array_unique(array_column($pending, 'invited_by'))));

        return Inertia::render('Workspace/Create', [
            'invitations' => array_map(fn (array $i): array => ['id' => $i['id'], 'workspace' => $i['workspace']['name'], 'invited_by' => $inviters[$i['invited_by']] ?? '', 'role' => $i['role']], $pending),
            'workspaceLanguage' => $settings->locale($sub), // not "locale": that prop is the page's own language
        ]);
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

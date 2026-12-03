<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Accounts\Application\Queries\SignInUrl;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Actions\Invitations;
use App\Modules\Tenancy\Application\Actions\InviteLinks;
use App\Modules\Tenancy\Application\Queries\WaitingInvitations;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use App\Modules\Tenancy\Http\Requests\SignInAgainRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** Accept invitation (Figma 119:8841), join by link, and Settings · Members page. Thin. */
final class InvitationPageController
{
    /** M8.0: pages reached by a secret link are never indexed, cached or passed on as a Referer. */
    private const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function byToken(Request $request, Invitations $invitations, ProfileNames $names, AccountSettings $accounts, string $token): SymfonyResponse
    {
        if ($request->user() === null) {
            $preview = $invitations->preview($token);

            return $this->welcome($request, '/invite/'.$token, [
                'kind' => 'invitation',
                'valid' => $preview !== null,
                'workspace' => $preview['workspace'] ?? null,
                'invitedBy' => $preview === null ? null : ($names->of([$preview['invited_by']])[$preview['invited_by']] ?? ''),
                'email' => $preview === null ? null : self::masked($preview['email']),
                // The full address never sits in the page: this hop resolves it from the token.
                'signInUrl' => $preview === null ? SignInUrl::to() : '/invite/'.$token.'/sign-in',
            ]);
        }

        $sub = (string) $request->user()->getAuthIdentifier();
        $invitation = $invitations->byToken($sub, $token);
        // M8.0: an old link (resent, or sent again after it ran out) leads its addressee on.
        if ($invitation === null || ($invitation['for_me'] && $invitation['state'] !== 'pending')) {
            $replacement = $invitations->replacementFor($sub, $token);
            if ($replacement !== null) {
                return redirect('/invitations/'.$replacement);
            }
        }

        return $this->page($request, $invitation, $names, $accounts, $sub, '/invite/'.$token.'/sign-in-again');
    }

    public function byId(Request $request, Invitations $invitations, ProfileNames $names, AccountSettings $accounts, string $invitation): SymfonyResponse
    {
        $sub = (string) $request->user()?->getAuthIdentifier();
        $mine = collect($invitations->mine($sub))->firstWhere('id', $invitation);

        return $this->page($request, $mine === null ? null : [...$mine, 'for_me' => true], $names, $accounts, $sub, null);
    }

    /** spec 12 step 1 (Figma 119:8896, 119:8841): a new workspace — or the invitations waiting for me first. */
    public function createPage(Request $request, WaitingInvitations $waiting, AccountSettings $settings): Response
    {
        $sub = (string) $request->user()?->getAuthIdentifier();

        return Inertia::render('Workspace/Create', [
            'invitations' => $waiting->handle($sub),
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

    public function joinPage(Request $request, InviteLinks $links, AccountSettings $accounts, string $token): SymfonyResponse
    {
        $workspace = $links->peek($token);
        if ($request->user() === null) {
            // An invite link names no person: the workspace only, and no hint for ventSSO.
            return $this->welcome($request, '/join/'.$token, [
                'kind' => 'link', 'valid' => $workspace !== null, 'workspace' => $workspace['name'] ?? null,
                'invitedBy' => null, 'email' => null, 'signInUrl' => SignInUrl::to(),
            ]);
        }
        $sub = (string) $request->user()->getAuthIdentifier();

        return $this->unlisted($request, Inertia::render('Invite/Join', ['token' => $token, 'workspace' => $workspace, 'emailUnverified' => $accounts->email($sub) === null]));
    }

    public function join(Request $request, InviteLinks $links, string $token): JsonResponse
    {
        return new JsonResponse(['data' => $links->join((string) $request->user()?->getAuthIdentifier(), $token)]);
    }

    /**
     * M8.0: "Sign in again" (an unconfirmed address) or "Sign in with another account": signs out
     * here only and starts a ventSSO sign-in that comes back to this invitation. The invited address
     * goes to ventSSO as the hint — only for a link that still works — and is never shown here.
     */
    public function signInAgain(SignInAgainRequest $request, Invitations $invitations, string $token): SymfonyResponse
    {
        return $this->restartSignIn($request, '/invite/'.$token, $invitations->addressFor($token));
    }

    /**
     * M8.0: the signed-out page's button — on to ventSSO with the invited address as the hint
     * (only for a link that still works), so the address is never part of the page itself.
     */
    public function signIn(Request $request, Invitations $invitations, string $token): SymfonyResponse
    {
        $request->session()->put('url.intended', url('/invite/'.$token));

        return redirect(SignInUrl::to($invitations->addressFor($token)));
    }

    public function joinSignInAgain(SignInAgainRequest $request, string $token): SymfonyResponse
    {
        return $this->restartSignIn($request, '/join/'.$token, null);
    }

    public function members(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        if ($context->role === 'guest') {
            throw new ResourceNotFound; // guests have no members page (spec 5.1)
        }

        return Inertia::render('Settings/Members', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }

    /** @param  array<string, mixed>|null  $invitation */
    private function page(Request $request, ?array $invitation, ProfileNames $names, AccountSettings $accounts, string $sub, ?string $signInAgainUrl): SymfonyResponse
    {
        if ($invitation !== null) {
            $by = (string) $invitation['invited_by'];
            $invitation['invited_by'] = ['sub' => $by, 'name' => $names->of([$by])[$by] ?? ''];
        }

        // M8.0: ventSSO gave no confirmed address (it is dropped at sign-in) — not "another account".
        return $this->unlisted($request, Inertia::render('Invite/Accept', ['invitation' => $invitation, 'emailUnverified' => $accounts->email($sub) === null, 'signInAgainUrl' => $signInAgainUrl]));
    }

    /** M8.0: pages reached by a secret link are never indexed, cached or passed on as a Referer. */
    private function unlisted(Request $request, Response $page): SymfonyResponse
    {
        $response = $page->toResponse($request);
        $response->headers->add(self::HEADERS);

        return $response;
    }

    /**
     * M8.0: the signed-out page. After signing in, ventSSO's callback comes back here (url.intended).
     *
     * @param  array{kind: string, valid: bool, workspace: string|null, invitedBy: string|null, email: string|null, signInUrl: string}  $props
     */
    private function welcome(Request $request, string $path, array $props): SymfonyResponse
    {
        $request->session()->put('url.intended', url($path));

        return $this->unlisted($request, Inertia::render('Invite/Welcome', $props));
    }

    private function restartSignIn(Request $request, string $back, ?string $hint): SymfonyResponse
    {
        $to = SignInUrl::to($hint, $request instanceof SignInAgainRequest ? $request->prompt() : null);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('url.intended', url($back));

        // From the app (an Inertia visit) the sign-in ends on ventSSO's domain: a full page visit.
        return $request->header('X-Inertia') ? Inertia::location(url($to)) : redirect($to);
    }

    /** "ka•••@example.test": enough to recognise one's own address on a shared screen. */
    private static function masked(string $email): string
    {
        $at = mb_strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '•••';
        }
        // At most two characters of the local part, and never all of it.
        $shown = $at <= 2 ? 1 : 2;

        return ($at === 1 ? '' : mb_substr($email, 0, $shown)).'•••'.mb_substr($email, $at);
    }
}

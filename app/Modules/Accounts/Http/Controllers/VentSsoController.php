<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Application\Actions\SignInWithVentSso;
use App\Modules\Accounts\Application\Queries\SignInUrl;
use App\Modules\Accounts\Http\Requests\SignInRedirectRequest;
use App\Modules\Platform\Application\Support\VentCookie;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class VentSsoController
{
    public function redirect(SignInRedirectRequest $request): SymfonyRedirect
    {
        $driver = Socialite::driver('ventsso');
        // With the live organisation API: every membership rides on the sign-in (`organizations` claim).
        if (config('venttask.live_flags.ventsso') && method_exists($driver, 'scopes')) {
            $driver->scopes(['organizations']);
        }
        // M8.0: the invited address for ventSSO's form, and "ask again" / "another account". Kept for
        // one automatic restart after a failed callback; never logged.
        $hints = $request->hints();
        $request->session()->put('sso.authorize', $hints);
        if ($hints !== [] && method_exists($driver, 'with')) {
            $driver->with($hints);
        }

        return $driver->redirect();
    }

    public function callback(Request $request, SignInWithVentSso $signIn): RedirectResponse|InertiaResponse
    {
        // M8.0: ventSSO sent the browser back without a sign-in. A refusal is the person's answer:
        // say so and offer to try again. Anything else (an old or replayed code, a lost session)
        // starts the sign-in once more by itself — never a 500 page whose Retry replays the code.
        $error = $request->query('error');
        if ($error === 'access_denied') {
            return $this->failed($request, 'denied');
        }
        try {
            $ventUser = $error === null ? Socialite::driver('ventsso')->user() : null;
        } catch (InvalidStateException|GuzzleException) { // a stale state, a used code, ventSSO unreachable
            $ventUser = null;
        }
        if ($ventUser === null) {
            return $this->restartOnce($request);
        }

        $profile = $signIn->handle($ventUser, $request->header('Accept-Language'));

        Auth::login($profile);
        $request->session()->regenerate();
        $request->session()->forget(['sso.restarted', 'sso.authorize']);

        return redirect()->intended('/app');
    }

    /** One automatic restart, keeping where the person was going (url.intended) and the same hint. */
    private function restartOnce(Request $request): RedirectResponse|InertiaResponse
    {
        // /auth/redirect always leaves `sso.authorize` behind: without it this browser kept no session
        // (cookies blocked or lost), so the restart flag could not be kept either — no restart, or
        // the two sites would send the browser back and forth for ever.
        if ($request->session()->pull('sso.restarted') === true || ! $request->session()->has('sso.authorize')) {
            return $this->failed($request, 'expired');
        }
        $request->session()->put('sso.restarted', true);

        return redirect($this->retryUrl($request));
    }

    private function failed(Request $request, string $reason): InertiaResponse
    {
        return Inertia::render('Auth/SignInFailed', ['reason' => $reason, 'retryUrl' => $this->retryUrl($request)]);
    }

    private function retryUrl(Request $request): string
    {
        $hints = $request->session()->get('sso.authorize');
        $hints = is_array($hints) ? $hints : [];

        return SignInUrl::to($hints['login_hint'] ?? null, $hints['prompt'] ?? null);
    }

    public function logout(Request $request): RedirectResponse|SymfonyResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // M5.6 security S1: ventSSO ends its own session as well (OIDC RP-initiated logout) — else the
        // next visit would sign the same person in again without a word, on a shared device too. It
        // sends the browser back to /signed-out, which does not sign in by itself.
        $endSession = rtrim((string) config('services.ventsso.base_url'), '/').'/oauth/logout?'.http_build_query([
            'client_id' => config('services.ventsso.client_id'),
            'post_logout_redirect_uri' => url('/signed-out'),
        ]);

        // From the shell (an Inertia XHR) the redirect ends on ventSSO's own domain, which an XHR
        // cannot follow: ask Inertia for a full page visit instead (409 + X-Inertia-Location).
        // The browser forgets what this person kept on the device (offline queue, view drafts).
        if ($request->header('X-Inertia')) {
            $response = Inertia::location($endSession);
            $response->headers->set('Clear-Site-Data', '"storage"');

            return $response;
        }

        return redirect()->away($endSession)->withHeaders(['Clear-Site-Data' => '"storage"']);
    }

    /** Where ventSSO sends the browser after signing out: says so, and offers to sign in again. */
    public function signedOut(): InertiaResponse
    {
        // M5.7: the "Cookie settings" link opens ventCookie's preferences where its loader runs.
        return Inertia::render('Auth/SignedOut', ['cookieSettings' => VentCookie::configured()]);
    }
}

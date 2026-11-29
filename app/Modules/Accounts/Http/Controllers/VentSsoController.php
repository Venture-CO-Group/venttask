<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Application\Actions\SignInWithVentSso;
use App\Modules\Platform\Application\Support\VentCookie;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class VentSsoController
{
    public function redirect(): SymfonyRedirect
    {
        $driver = Socialite::driver('ventsso');
        // With the live organisation API: every membership rides on the sign-in (`organizations` claim).
        if (config('venttask.live_flags.ventsso') && method_exists($driver, 'scopes')) {
            $driver->scopes(['organizations']);
        }

        return $driver->redirect();
    }

    public function callback(Request $request, SignInWithVentSso $signIn): RedirectResponse
    {
        $profile = $signIn->handle(Socialite::driver('ventsso')->user(), $request->header('Accept-Language'));

        Auth::login($profile);
        $request->session()->regenerate();

        return redirect()->intended('/app');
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

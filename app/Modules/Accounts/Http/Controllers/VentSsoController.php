<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Application\Actions\SignInWithVentSso;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;

final class VentSsoController
{
    public function redirect(): SymfonyRedirect
    {
        return Socialite::driver('ventsso')->redirect();
    }

    public function callback(Request $request, SignInWithVentSso $signIn): RedirectResponse
    {
        $profile = $signIn->handle(Socialite::driver('ventsso')->user(), $request->header('Accept-Language'));

        Auth::login($profile);
        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}

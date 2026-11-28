<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Localization\Domain\SupportedLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * M5.9 (UI/UX 5.12): the public landing, rendered here on the server — no app bundle, so the
 * first paint is the HTML itself (spec 19). `/` speaks the browser's language and sends a signed-in
 * person into the app; `/{locale}` is each language's own address (shareable, indexable).
 */
final class LandingController
{
    public function __invoke(Request $request, Messages $messages, ?string $locale = null): Response|RedirectResponse
    {
        $user = $request->user();
        if ($locale === null && $user !== null) {
            return redirect('/app');
        }
        $language = $locale === null ? SupportedLocale::fromBrowser($request->header('Accept-Language')) : SupportedLocale::from($locale);
        app()->setLocale($language->value);

        $intended = (string) $request->session()->get('url.intended', '');
        $t = fn (string $key, array $values = []): string => $values === []
            ? $messages->text($language->value, "landing.{$key}")
            : $messages->format($language->value, "landing.{$key}", $values);

        return response()->view('landing', [
            't' => $t,
            'locale' => $language->value,
            'name' => $user === null ? null : (string) ($user->getAttribute('name') ?? ''),
            'invited' => $user === null && preg_match('#/(join|invite)/[A-Za-z0-9]+$#', $intended) === 1,
            'inviteInvalid' => $request->query('invite') === 'invalid',
            'locales' => array_map(fn (SupportedLocale $l): array => ['code' => $l->value, 'name' => $l->nativeName(), 'myDay' => $messages->text($l->value, 'nav.myDay')], SupportedLocale::cases()),
        ])->header('Content-Language', $language->value);
    }

    /** GET /join-link?link=… — a pasted invite link of this site opens; anything else does not. */
    public function invite(Request $request): RedirectResponse
    {
        $link = trim((string) $request->query('link', ''));
        if (preg_match('#/(join/[A-Za-z0-9]{32}|invite/[A-Za-z0-9]{48})/?$#', $link, $m) === 1) {
            return redirect('/'.$m[1]);
        }

        return redirect('/?invite=invalid#entry');
    }
}

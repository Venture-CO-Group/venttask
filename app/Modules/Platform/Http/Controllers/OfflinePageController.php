<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use App\Modules\Localization\Domain\SupportedLocale;
use App\Modules\Platform\Domain\ResourceNotFound;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * M5.4: the page the service worker keeps for when there is no network. The worker stores it on
 * the device, so it carries nothing personal: the route runs without the web middleware (no
 * session, no cookie, no shared shell props) and the language comes from the path — the account's,
 * sent by the page — or else from the browser.
 */
final class OfflinePageController
{
    public function __invoke(Request $request, ?string $locale = null): Response
    {
        $language = $locale === null
            ? SupportedLocale::fromBrowser($request->header('Accept-Language'))
            : (SupportedLocale::tryFrom($locale) ?? throw new ResourceNotFound);
        app()->setLocale($language->value);

        return Inertia::render('Errors/Status', ['status' => 0, 'reference' => null, 'locale' => $language->value]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Localization\Http\Middleware;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Localization\Domain\SupportedLocale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The language is the account's (spec 13.6), never the workspace's. Guests get the browser
 * language if it is one of the five, else English. ?locale=xx turns on pseudo-localisation,
 * outside production only.
 */
final class SetLocale
{
    public const PSEUDO = 'xx';

    public function __construct(private readonly AccountSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $sub = $request->user()?->getAuthIdentifier();

        $locale = is_string($sub)
            ? (SupportedLocale::tryFrom($this->settings->locale($sub)) ?? SupportedLocale::English)->value
            : SupportedLocale::fromBrowser($request->header('Accept-Language'))->value;

        if ($request->query('locale') === self::PSEUDO && ! app()->isProduction()) {
            $locale = self::PSEUDO;
        }

        app()->setLocale($locale);

        return $next($request);
    }
}

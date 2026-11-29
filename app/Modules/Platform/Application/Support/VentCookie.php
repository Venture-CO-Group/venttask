<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Support;

use Illuminate\Http\Request;

/**
 * M5.7: whether ventCookie's consent loader runs for this request — only on the public pages
 * (config venttask.ventcookie.public_routes), and only with a domain token AND an SRI hash (an
 * unpinned loader is never shipped). Signed-in pages carry no tracking, so no loader.
 */
final class VentCookie
{
    public const ORIGIN = 'https://cookie.ventureco.app';

    public static function configured(): bool
    {
        $vc = (array) config('venttask.ventcookie');

        return filled($vc['domain_token'] ?? null) && filled($vc['loader_sri'] ?? null) && filled($vc['loader_src'] ?? null);
    }

    public static function on(?Request $request): bool
    {
        $routes = (array) config('venttask.ventcookie.public_routes', []);

        // Not for a signed-in person (M5 security review N2): the app tracks no one who is signed in.
        return self::configured() && $request !== null && $request->user() === null && $routes !== [] && $request->routeIs(...$routes);
    }

    /** The loader's origin (for the CSP), from its configured URL. */
    public static function origin(): string
    {
        $parts = parse_url((string) config('venttask.ventcookie.loader_src'));

        return is_array($parts) && isset($parts['scheme'], $parts['host']) ? $parts['scheme'].'://'.$parts['host'] : self::ORIGIN;
    }
}

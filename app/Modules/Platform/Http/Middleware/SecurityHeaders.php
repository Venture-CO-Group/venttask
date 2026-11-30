<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Platform\Application\Support\VentCookie;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * The app's own security headers on every answer (HUMAN-QUEUE H32), whatever proxy sits in front:
 *
 * - Content Security Policy: scripts, styles, fonts, workers and the manifest from this origin only;
 *   connections to this origin (Reverb's WebSocket included) and the file store's presigned endpoint;
 *   images also from that endpoint (previews) and data:/blob: (thumbnails, avatars drawn in the page);
 *   no plugins, no framing, no <base>; forms post here — and the logout leaves for ventSSO.
 *   Inline style attributes stay allowed (Vue binds styles); inline script does not.
 * - HSTS once served over https in production (the dev box speaks plain http too).
 * - No sniffing, no framing, a strict referrer, no camera / microphone / geolocation / payment.
 * - The colour-scheme client hint (M6.2): not security, but every page needs it before its first paint.
 *
 * While Vite's dev server runs (public/hot), the policy steps aside: its client is another origin.
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        $headers = $response->headers;

        if (app()->isProduction() || ! Vite::isRunningHot()) {
            $headers->set('Content-Security-Policy', $this->policy($request));
        }
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        // A page may be stricter (M6.6 E3: the public form sends no Referer at all — its URL is a secret).
        if (! $headers->has('Referrer-Policy')) {
            $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        // M6.2 (H43): ask for the colour-scheme hint, so a "system" theme is painted right the first time.
        $headers->set('Accept-CH', 'Sec-CH-Prefers-Color-Scheme');
        $headers->set('Critical-CH', 'Sec-CH-Prefers-Color-Scheme');
        $vary = array_filter(array_map('trim', explode(',', (string) $headers->get('Vary'))));
        $headers->set('Vary', implode(', ', array_unique([...$vary, 'Sec-CH-Prefers-Color-Scheme'])));
        if ($request->isSecure() && app()->isProduction()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    private function policy(Request $request): string
    {
        $files = self::origin((string) config('venttask.files.s3.public_endpoint'));
        $sso = self::origin((string) config('services.ventsso.base_url'));
        $socket = ($request->isSecure() ? 'wss://' : 'ws://').$request->getHttpHost();
        // M5.7: ventCookie's loader and its API, on the public pages only.
        $consent = VentCookie::on($request) ? VentCookie::origin() : '';

        return implode('; ', [
            "default-src 'self'",
            trim("script-src 'self' {$consent}"),
            "style-src 'self' 'unsafe-inline'",
            "font-src 'self'",
            trim("img-src 'self' data: blob: {$files}"),
            trim("media-src 'self' blob: {$files}"),
            trim(preg_replace('/\s+/', ' ', "connect-src 'self' {$socket} {$files} {$consent}") ?? ''),
            "worker-src 'self'",
            "manifest-src 'self'",
            "object-src 'none'",
            "frame-src 'none'",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            trim("form-action 'self' {$sso}"),
        ]);
    }

    /** scheme://host[:port] of a URL, or '' when it has none. */
    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}

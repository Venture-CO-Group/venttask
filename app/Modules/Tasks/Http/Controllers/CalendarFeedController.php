<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Tasks\Application\Queries\CalendarFeed;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;

/**
 * GET /ics/u/{token}.ics — M6.8 I1 (Figma 136:17085 dev note 1): the personal calendar feed, outside
 * every session (calendar clients carry no cookie). The token is the only key: an unknown, revoked or
 * malformed one, and an erased account, all get the same small 404 — same body, same headers. Every
 * request counts against the per-address limit (the route's throttle, before the lookup) and a found
 * feed against its own hourly limit.
 *
 * The token never leaves the path: no Referer onward, never cached by anyone in between (no-store),
 * never indexed, never logged (logs carry the feed's id). A client that sends the ETag it saw gets a
 * 304 while nothing changed.
 */
final class CalendarFeedController
{
    private const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __invoke(Request $request, string $token, CalendarFeed $feeds): Response
    {
        $feed = $feeds->resolve($token);
        if ($feed === null) {
            return self::missing();
        }
        $key = 'ics:feed:'.$feed->id;
        $max = (int) config('venttask.integrations.ics_per_feed_hour');
        if (app()->environment('local')) {
            $max *= max(1, (int) config('venttask.throttle_multiplier', 1));
        }
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return new Response("Too many requests\n", 429, [...self::HEADERS, 'Content-Type' => 'text/plain; charset=utf-8', 'Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 3600);

        $body = $feeds->render($feed);
        $feeds->touch($feed);
        $etag = '"'.substr(hash('sha256', $body), 0, 32).'"';
        $headers = [...self::HEADERS, 'ETag' => $etag];
        if (in_array($etag, array_map('trim', explode(',', (string) $request->header('If-None-Match', ''))), true)) {
            return new Response('', 304, $headers);
        }

        return new Response($body, 200, [
            ...$headers,
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="venttask.ics"',
        ]);
    }

    private static function missing(): Response
    {
        return new Response("Not found\n", 404, [...self::HEADERS, 'Content-Type' => 'text/plain; charset=utf-8']);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Localization\Domain\SupportedLocale;
use App\Modules\Tasks\Application\Queries\PublicBoard;
use App\Modules\Tasks\Domain\BoardLinkRefused;
use App\Modules\Tasks\Http\Resources\PublicBoardResource;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\HtmlString;
use IntlDateFormatter;
use IntlDatePatternGenerator;

/**
 * M7.9 (ADR-0023; Figma 167:26634 dev notes 4–5): the read-only public board at /b/{token} — outside
 * the app shell and every session (no cookie of ours), server-rendered in the browser's language (or
 * ?lang=), with its own small stylesheet and script, never the app bundle, no Reverb. Cards do not open.
 *
 * Every failure is the same 404 page. The answer is never cached or indexed and sends no Referer
 * onward. The token lives in the path only: never echoed in the page, never logged (RedactSecretPaths).
 */
final class PublicBoardController
{
    private const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    /** A placeholder the escaped sentence carries until the markup for a value goes in (one key, one sentence). */
    private const SLOT = "\u{E000}";

    public function __invoke(Request $request, string $token, PublicBoard $boards, Messages $messages): Response
    {
        $locale = self::locale($request);
        try {
            $board = PublicBoardResource::make($boards->board($boards->resolve($token)));
        } catch (BoardLinkRefused) {
            return $this->page($request, $messages, $locale, null, 404);
        }

        return $this->page($request, $messages, $locale, $board);
    }

    /** @param  array<string, mixed>|null  $board */
    private function page(Request $request, Messages $messages, string $locale, ?array $board, int $status = 200): Response
    {
        app()->setLocale($locale);
        // A value never carries the placeholder itself (a workspace name with U+E000 would move the markup).
        $t = fn (string $key, array $values = []): string => $values === []
            ? $messages->text($locale, "publicboard.{$key}")
            : $messages->format($locale, "publicboard.{$key}", array_map(fn ($v) => is_string($v) && $v !== self::SLOT ? str_replace(self::SLOT, '', $v) : $v, $values));
        // One sentence, one key: a value that needs its own markup goes in after escaping.
        $rich = fn (string $key, array $values, string $html): HtmlString => new HtmlString(str_replace(self::SLOT, $html, e($t($key, $values))));
        $hint = $request->header('Sec-CH-Prefers-Color-Scheme');
        $themes = (bool) config('venttask.features.light_theme');
        $day = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, (new IntlDatePatternGenerator($locale))->getBestPattern('MMMd'));
        $stamp = new IntlDateFormatter($locale, IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, 'UTC');

        return response()->view('public-board', [
            't' => $t,
            'rich' => $rich,
            'slot' => self::SLOT,
            'day' => fn (string $iso): string => (string) $day->format(new \DateTimeImmutable($iso, new \DateTimeZone('UTC'))),
            'stamp' => fn (string $iso): string => (string) $stamp->format(new \DateTimeImmutable($iso, new \DateTimeZone('UTC'))),
            'locale' => $locale,
            'theme' => $themes && $hint === 'light' ? 'light' : 'dark',
            'themeAuto' => $themes && ! in_array($hint, ['light', 'dark'], true),
            'board' => $board,
        ], $status, [...self::HEADERS, 'Content-Language' => $locale, 'Vary' => 'Accept-Language, Sec-CH-Prefers-Color-Scheme']);
    }

    private static function locale(Request $request): string
    {
        $picked = SupportedLocale::tryFrom((string) $request->query('lang', ''));

        return ($picked ?? SupportedLocale::fromBrowser($request->header('Accept-Language')))->value;
    }
}

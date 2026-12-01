<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

/**
 * A user-given name as one plain line (M6.11 review, security minor 2): no control characters
 * (CR / LF / tab among them), no line or paragraph separators, no bidi overrides that would turn
 * "fdp.png" into a look-alike — each becomes a space, runs of whitespace collapse to one, trimmed.
 * For file names on upload and for anything that lands in an e-mail subject or heading.
 */
final class OneLine
{
    public static function of(string $text): string
    {
        $clean = preg_replace('/[\p{Cc}\x{2028}\x{2029}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $text);
        $clean = preg_replace('/\s+/u', ' ', $clean ?? '');

        return trim($clean ?? '');
    }
}

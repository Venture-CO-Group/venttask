<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

/**
 * M7.14 (Figma 167:26650 dev note 2): the only address a Claude project link may hold —
 * https://claude.ai/project/<uuid>, nothing before or after it (no userinfo, port, other host or
 * subdomain, trailing slash, query or fragment), a lower-case canonical UUID. Compared as bytes, so
 * an IDN lookalike or its punycode never matches; `\z` (not `$`), so a trailing newline does not pass.
 * The database repeats the rule (CHECK).
 *
 * The label is plain text shown on the chip: no control characters, line / paragraph separators,
 * bidi marks, overrides or isolates, invisible format characters (zero-width space / non-joiner,
 * word joiner and invisible operators, BOM) or Unicode tag characters — they could make the chip read
 * as something else or hide text. The zero-width joiner (U+200D) stays: emoji sequences need it.
 */
final class ClaudeProjectUrl
{
    public const PATTERN = '/\Ahttps:\/\/claude\.ai\/project\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D';

    public const LABEL_MAX = 120;

    public const LABEL_PATTERN = '/\A[^\p{Cc}\p{Zl}\p{Zp}\x{061C}\x{200B}\x{200C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]*\z/u';

    public static function valid(mixed $url): bool
    {
        return is_string($url) && preg_match(self::PATTERN, $url) === 1;
    }

    public static function validLabel(mixed $label): bool
    {
        return is_string($label) && mb_strlen($label) <= self::LABEL_MAX && preg_match(self::LABEL_PATTERN, $label) === 1;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

/**
 * M7.14 (Figma 167:26650 dev note 2): the only address a Claude project link may hold —
 * https://claude.ai/project/<uuid>, nothing before or after it (no userinfo, port, other host or
 * subdomain, trailing slash, query or fragment), a lower-case canonical UUID. Compared as bytes, so
 * an IDN lookalike or its punycode never matches. The database repeats the rule (CHECK).
 */
final class ClaudeProjectUrl
{
    public const PATTERN = '/\Ahttps:\/\/claude\.ai\/project\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D';

    public const LABEL_MAX = 120;

    public static function valid(mixed $url): bool
    {
        return is_string($url) && preg_match(self::PATTERN, $url) === 1;
    }
}

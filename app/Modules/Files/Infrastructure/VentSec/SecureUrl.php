<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure\VentSec;

/** Tokens and file bytes go over HTTPS only; plain HTTP is allowed in local and test runs. */
final class SecureUrl
{
    public static function ok(string $url): bool
    {
        return str_starts_with($url, 'https://')
            || (str_starts_with($url, 'http://') && app()->environment('local', 'testing'));
    }
}

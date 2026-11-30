<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain;

/**
 * The browser hands us a URL that the server later POSTs to: only the known browser push services,
 * over https, on the default port — anything else would let a client point the server at an
 * arbitrary host (SSRF). The list is config('venttask.web_push.hosts'); `*.` allows subdomains.
 */
final class PushEndpoint
{
    /** @param  list<string>  $hosts */
    public static function allowed(string $url, array $hosts): bool
    {
        if (strlen($url) > 1024 || preg_match('/[\s\x00-\x1f]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || ! isset($parts['path'])) {
            return false;
        }
        foreach ($hosts as $allowed) {
            $allowed = strtolower($allowed);
            if (str_starts_with($allowed, '*.') ? str_ends_with($host, substr($allowed, 1)) : $host === $allowed) {
                return true;
            }
        }

        return false;
    }

    public static function hash(string $url): string
    {
        return hash('sha256', $url);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Platform\Providers;

use Illuminate\Support\ServiceProvider;
use RuntimeException;

class PlatformServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        self::assertSafeTrustedProxies(config('trustedproxy.proxies'));

        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
    }

    /**
     * Allowlist: every entry must be a concrete IP or a CIDR narrower than /0. Wildcards, /0
     * ranges and Laravel's REMOTE_ADDR / PRIVATE_SUBNETS keywords all mean "believe
     * X-Forwarded-For from any caller", which defeats the throttle and spoofs client IPs.
     */
    public static function assertSafeTrustedProxies(mixed $proxies): void
    {
        $entries = is_string($proxies) ? explode(',', $proxies) : (is_array($proxies) ? $proxies : []);

        foreach ($entries as $entry) {
            $entry = is_string($entry) ? trim($entry) : '';

            if ($entry === '' && is_string($proxies) && trim($proxies) === '') {
                continue;
            }

            if (! self::isNarrowIpOrCidr($entry)) {
                throw new RuntimeException('TRUSTED_PROXIES accepts only IPs or CIDRs narrower than /0; leave it empty behind Caddy.');
            }
        }
    }

    private static function isNarrowIpOrCidr(string $entry): bool
    {
        [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if ($prefix === null) {
            return true;
        }

        $max = str_contains((string) $ip, ':') ? 128 : 32;

        return ctype_digit($prefix) && (int) $prefix >= 1 && (int) $prefix <= $max;
    }
}

<?php

declare(strict_types=1);

return [

    /*
    | Proxies whose X-Forwarded-* headers are trusted (read by Laravel's TrustProxies middleware).
    | Keep it empty: Caddy speaks FastCGI, so REMOTE_ADDR is already the real client and
    | X-Forwarded-For must not be believed. "*" / "**" are refused at boot (PlatformServiceProvider).
    */
    'proxies' => env('TRUSTED_PROXIES') ?: null,

];

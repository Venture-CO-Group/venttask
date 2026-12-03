<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain\Contracts;

/** Resolves a host name to its addresses (A and AAAA) — for the SSRF check and IP pinning (ADR-0021). */
interface DnsResolver
{
    /** @return list<string> every IPv4 / IPv6 address of the host; [] when it does not resolve */
    public function resolve(string $host): array;
}

<?php

declare(strict_types=1);

namespace App\Modules\Api\Infrastructure;

use App\Modules\Api\Domain\Contracts\DnsResolver;

/** The system resolver's A and AAAA records (never /etc/hosts: a local alias cannot pass for a public host). */
final class SystemDnsResolver implements DnsResolver
{
    public function resolve(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (! is_array($records)) {
            return [];
        }
        $ips = [];
        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip) && $ip !== '') {
                $ips[] = $ip;
            }
        }

        return array_values(array_unique($ips));
    }
}

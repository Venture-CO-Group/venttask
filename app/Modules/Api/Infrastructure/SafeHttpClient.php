<?php

declare(strict_types=1);

namespace App\Modules\Api\Infrastructure;

use App\Modules\Api\Domain\Contracts\DnsResolver;
use App\Modules\Api\Domain\Contracts\WebhookTransport;
use App\Modules\Api\Domain\EgressPolicy;
use App\Modules\Api\Domain\PinnedRequest;
use App\Modules\Api\Domain\TransportResult;
use App\Modules\Api\Domain\WebhookUrlRejected;

/**
 * ADR-0021: the only way a webhook leaves the server. On save (check) and before every attempt (post):
 * the URL passes EgressPolicy, the host resolves, and EVERY address it resolves to is public — one
 * private answer refuses the whole name (a round-robin cannot smuggle an internal address). The
 * attempt then connects to the first checked address only (IP pinning in the transport).
 */
final class SafeHttpClient
{
    public function __construct(
        private readonly DnsResolver $dns,
        private readonly WebhookTransport $transport,
    ) {}

    public function available(): bool
    {
        return $this->transport->available();
    }

    /**
     * The save-time check.
     *
     * @throws WebhookUrlRejected
     */
    public function check(string $url): void
    {
        $this->pin($url);
    }

    /** @param array<string, string> $headers */
    public function post(string $url, array $headers, string $body): TransportResult
    {
        if (! $this->transport->available()) {
            return TransportResult::failed('egress_off');
        }
        try {
            [$target, $ip] = $this->pin($url);
        } catch (WebhookUrlRejected $e) {
            return TransportResult::failed(match ($e->reason) {
                'unresolvable' => 'dns_failed',
                'private' => 'address_blocked',
                default => 'url_rejected',
            });
        }

        return $this->transport->post(new PinnedRequest(trim($url), $target['host'], $target['port'], $ip, $headers, $body));
    }

    /**
     * @return array{0: array{host: string, port: int}, 1: string} the parsed target and the address to connect to
     *
     * @throws WebhookUrlRejected
     */
    private function pin(string $url): array
    {
        $target = EgressPolicy::url($url);
        $ips = $this->dns->resolve($target['host']);
        if ($ips === []) {
            throw WebhookUrlRejected::because('unresolvable');
        }
        foreach ($ips as $ip) {
            if (! EgressPolicy::publicAddress($ip)) {
                throw WebhookUrlRejected::because('private');
            }
        }

        return [$target, $ips[0]];
    }
}

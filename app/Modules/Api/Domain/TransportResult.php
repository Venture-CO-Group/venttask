<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

/**
 * What one attempt came to: the status code (null when no answer came), how long it took and a short
 * error code (timeout, connection_failed, tls_failed, dns_failed, address_blocked, url_rejected,
 * network_failed, egress_off). Only 2xx is success — a 3xx is never followed. No response body is kept.
 */
final readonly class TransportResult
{
    public function __construct(
        public ?int $status,
        public int $durationMs,
        public ?string $error = null,
    ) {}

    public static function failed(string $error, int $durationMs = 0): self
    {
        return new self(null, $durationMs, $error);
    }

    public function ok(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300;
    }
}

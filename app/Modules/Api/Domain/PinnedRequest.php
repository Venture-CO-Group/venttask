<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

/** One webhook POST, pinned to an address that passed the egress rule (ADR-0021). */
final readonly class PinnedRequest
{
    public const TIMEOUT_MS = 5000;

    public const MAX_READ_BYTES = 65536;

    /** @param array<string, string> $headers */
    public function __construct(
        public string $url,
        public string $host,
        public int $port,
        public string $ip,
        public array $headers,
        public string $body,
        public int $timeoutMs = self::TIMEOUT_MS,
        public int $maxReadBytes = self::MAX_READ_BYTES,
    ) {}
}

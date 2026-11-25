<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain;

use DateTimeImmutable;

final readonly class PresignedUpload
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $key,
        public string $url,
        public array $headers,
        public DateTimeImmutable $expiresAt,
    ) {}
}

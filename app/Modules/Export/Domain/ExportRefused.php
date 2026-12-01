<?php

declare(strict_types=1);

namespace App\Modules\Export\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Closing review S4: a person queues only a few large project exports an hour (each is a long build). */
final class ExportRefused extends HttpException implements HasErrorCode
{
    private function __construct(int $status, string $message, private readonly string $errorCode, int $retryAfter)
    {
        parent::__construct($status, $message, null, ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    public static function tooMany(int $retryAfter): self
    {
        return new self(429, 'Too many exports this hour. Try again later.', 'export_rate_limited', $retryAfter);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}

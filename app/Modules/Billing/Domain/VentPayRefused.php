<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

use RuntimeException;

/** ventPay answered a request with a 4xx (RFC 7807): the status and its problem type, nothing else. */
final class VentPayRefused extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $problem)
    {
        parent::__construct("ventPay refused the request ({$status} {$problem}).");
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain;

use RuntimeException;

/**
 * ventMail refused this letter for good (bad template, suppressed address, unverified sender…):
 * sending it again with the same content will not help. Transient trouble (timeouts, 429, 5xx,
 * "still in progress") is a different exception and is tried again.
 */
final class MailRejected extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason)
    {
        parent::__construct("ventMail refused the letter ({$status} {$reason})");
    }
}

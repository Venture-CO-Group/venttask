<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use RuntimeException;

/** Sealing or opening a secret failed: no library or key here, a tampered envelope, another aad. Never carries the secret. */
final class SealRefused extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The secret could not be sealed or opened.');
    }
}

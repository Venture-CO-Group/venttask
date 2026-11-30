<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Assistant;

use RuntimeException;

/** M6.9: a tool call the server will not take — its plan line is rejected and marked with $reason. */
final class InvalidToolCall extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}

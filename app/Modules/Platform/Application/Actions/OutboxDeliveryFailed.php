<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Actions;

use RuntimeException;
use Throwable;

/** @internal carries the failing row id out of the rolled-back delivery transaction */
final class OutboxDeliveryFailed extends RuntimeException
{
    public function __construct(public readonly string $outboxId, Throwable $previous)
    {
        parent::__construct('Outbox delivery failed.', 0, $previous);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

interface Outbox
{
    /**
     * Stores the event in the current database transaction; it is delivered (at least once)
     * only if that transaction commits. Outside a transaction this throws.
     *
     * @return string the event id
     */
    public function record(OutboxEvent $event): string;
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Tasks\Domain\Contracts\LoggedTime;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** Until M6.4 (T5) there are no time entries: the Dashboard's time cards keep their empty state. */
final class NoLoggedTime implements LoggedTime
{
    public function enabled(): bool
    {
        return false;
    }

    public function minutesFor(WorkspaceContext $context, array $taskIds): ?array
    {
        return null;
    }
}

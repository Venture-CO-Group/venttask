<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * T5's logged time, as the Dashboard reads it (M6.3 N9: "estimated vs logged", "time logged").
 * Time entries arrive with M6.4: until then the binding is NoLoggedTime and the cards show their
 * empty state. M6.4 binds its own implementation here — the Dashboard does not change.
 */
interface LoggedTime
{
    /** Whether time can be logged at all (false until M6.4): the cards show their empty state. */
    public function enabled(): bool;

    /**
     * Minutes logged per task (tasks with none may be missing); null while time tracking does not exist.
     *
     * @param  list<string>  $taskIds  tasks the viewer can see
     * @return array<string, int>|null
     */
    public function minutesFor(WorkspaceContext $context, array $taskIds): ?array;
}

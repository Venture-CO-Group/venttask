<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * T5's logged time, as the Dashboard reads it (M6.3 N9: "estimated vs logged", "time logged").
 * M6.4 binds DatabaseLoggedTime (time_entries); the Dashboard did not change.
 */
interface LoggedTime
{
    /** Whether time can be logged at all (false shows the cards' empty state). */
    public function enabled(): bool;

    /**
     * Minutes logged per top-level task, its subtasks' included (tasks with none may be missing);
     * null while time tracking does not exist.
     *
     * @param  list<string>  $taskIds  top-level tasks the viewer can see
     * @return array<string, int>|null
     */
    public function minutesFor(WorkspaceContext $context, array $taskIds): ?array;

    /**
     * M7.2a: minutes logged on these top-level tasks (their subtasks' included) per author — the
     * person who logged them; null while time tracking does not exist.
     *
     * @param  list<string>  $taskIds  top-level tasks the viewer can see
     * @return array<string, int>|null
     */
    public function minutesByAuthor(WorkspaceContext $context, array $taskIds): ?array;
}

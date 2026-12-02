<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Console;

use App\Modules\Tasks\Application\Actions\TaskAssignees;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-0027, nightly: tasks.assignee_sub must equal position 0 of task_assignees (null exactly when
 * the list is empty). A drift — e.g. a task assigned by the previous release during the deploy —
 * is repaired (the mirror's primary goes first) and logged by count, never by person.
 */
final class CheckAssigneesCommand extends Command
{
    protected $signature = 'tasks:check-assignees {--limit=5000}';

    protected $description = 'Repair tasks whose assignee list and primary assignee disagree';

    public function handle(TaskAssignees $assignees): int
    {
        $owner = DB::connection('pgsql_owner');
        $repaired = $owner->transaction(fn (): int => $assignees->repair($owner, (int) $this->option('limit')));
        if ($repaired > 0) {
            Log::warning('task_assignees drift repaired', ['event' => 'tasks.assignees.drift', 'count' => $repaired]);
        }
        $this->line("repaired: {$repaired}");

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Console;

use App\Modules\Tasks\Application\Actions\QueueAutomations;
use App\Modules\Tasks\Application\Jobs\RunAutomationJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Every 15 minutes (ADR-0022): the "Due date approaching" rules — one run per task and due day — and
 * any queued run whose job was lost (older than 5 minutes). Reads ids across workspaces as the owner
 * role; the work happens in each workspace's own scope.
 */
final class AutomationsDueCommand extends Command
{
    protected $signature = 'automations:due';

    protected $description = 'Queue due-date automation runs and re-queue lost ones';

    public function handle(QueueAutomations $queue): int
    {
        $owner = DB::connection('pgsql_owner');
        $rules = $owner->select(
            "select r.id, r.workspace_id from automation_rules r join workspaces w on w.id = r.workspace_id
             where r.deleted_at is null and r.enabled and r.paused_reason is null and r.trigger->>'type' = 'due.approaching' and w.deleted_at is null
             order by r.id",
        );
        $queued = 0;
        foreach ($rules as $rule) {
            $queued += $queue->dueSweep(trim((string) $rule->workspace_id), (string) $rule->id);
        }
        $lost = $owner->select("select id, workspace_id from automation_runs where status = 'queued' and created_at < now() - interval '5 minutes' order by id limit 500");
        foreach ($lost as $run) {
            RunAutomationJob::dispatch(trim((string) $run->workspace_id), (string) $run->id);
        }
        $this->line('automations: '.$queued.' due runs queued, '.count($lost).' re-queued');

        return self::SUCCESS;
    }
}

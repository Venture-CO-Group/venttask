<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/**
 * M6.13 (H19, owner 2026-12-01 "every personal reference empty"): an erased account follows no task,
 * open work is no longer theirs (unassigned; the version moves on, so an open editor sees the
 * change — rule 7), and no form hands new submissions to them. A completed task keeps its history:
 * its assignee shows as "Deleted user" (spec 18) — HUMAN-QUEUE H19 records this reading.
 */
final class ForgetErasedAssignments
{
    public function handle(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        $owner->table('task_followers')->where('sub', $event->sub)->delete();
        $owner->table('tasks')->where('assignee_sub', $event->sub)->whereNull('completed_at')
            ->update(['assignee_sub' => null, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);
        $owner->table('forms')->where('assignee_sub', $event->sub)->update(['assignee_sub' => null, 'updated_at' => now()]);
    }
}

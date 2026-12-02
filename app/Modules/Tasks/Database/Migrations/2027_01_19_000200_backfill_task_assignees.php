<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M7.2a (ADR-0027): today's single assignee becomes position 0 of the list. In batches of 2000
 * tasks (keyset on id) so no statement holds a long lock; idempotent (ON CONFLICT DO NOTHING), so a
 * re-run, or a task assigned by the old code between the two deploy steps, is safe — the nightly
 * tasks:check-assignees repairs any such drift.
 */
return new class extends Migration
{
    private const BATCH = 2000;

    /** Each batch commits on its own: no one long transaction, no long lock (review S2). */
    public $withinTransaction = false;

    public function up(): void
    {
        $after = '';
        do {
            $ids = DB::select(
                'select id from tasks where assignee_sub is not null and id > ? order by id limit ?',
                [$after, self::BATCH],
            );
            if ($ids === []) {
                break;
            }
            $last = trim((string) end($ids)->id);
            DB::statement(
                'insert into task_assignees (workspace_id, task_id, sub, position, created_at)
                 select workspace_id, id, assignee_sub, 0, now() from tasks
                  where assignee_sub is not null and id > ? and id <= ?
                 on conflict do nothing',
                [$after, $last],
            );
            $after = $last;
        } while (count($ids) === self::BATCH);
    }

    public function down(): void
    {
        // Expand-only: the rows mirror tasks.assignee_sub; dropping the table (previous migration) undoes it.
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.4 T5 (spec 23.4, Figma 142:21718 + dev notes). Expand-only: one new tenant table, two lookups.
 * - time_entries: a person's time on a task. `source` timer (the stopwatch: ended_at null while it
 *   runs, minutes null until it stops), manual (a duration, or from–to) or import (Asana). `spent_on`
 *   is the day in the author's time zone (an all-day DATE, spec 15.2).
 * - One running timer per person across ALL workspaces: a partial unique index on sub. An index does
 *   not care about RLS, so a start in workspace A collides with a timer running in B; the server only
 *   says "a timer is running elsewhere" (it cannot read B's row in A's scope, and does not try).
 * - venttask_running_timer(sub): where the person's timer runs (the topbar on every page, and the
 *   "stop it" of the conflict) — the authenticated sub only, ids and the start, no title.
 * - venttask_end_orphan_timer(sub, at): stops a timer left running in a workspace the person no longer
 *   belongs to (it would block every start otherwise); in a workspace they belong to, it does nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $app = (string) DB::connection('pgsql')->getConfig('username');

        Schema::workspaceTable('time_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->string('source', 8);
            $table->date('spent_on');
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->integer('minutes')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestampsTz();
            $table->index('task_id');
            $table->index(['workspace_id', 'sub', 'spent_on']);
        });
        DB::statement("ALTER TABLE time_entries ADD CONSTRAINT time_entries_source CHECK (source IN ('timer', 'manual', 'import'))");
        DB::statement('ALTER TABLE time_entries ADD CONSTRAINT time_entries_minutes CHECK (minutes IS NULL OR minutes BETWEEN 0 AND 100000)');
        // A timer has its start; it is running exactly while it has neither an end nor minutes.
        DB::statement("ALTER TABLE time_entries ADD CONSTRAINT time_entries_timer CHECK (source <> 'timer' OR (started_at IS NOT NULL AND (ended_at IS NULL) = (minutes IS NULL)))");
        // Anything else always has its minutes, and a from–to pair comes whole and in order.
        DB::statement("ALTER TABLE time_entries ADD CONSTRAINT time_entries_finished CHECK (source = 'timer' OR minutes IS NOT NULL)");
        DB::statement('ALTER TABLE time_entries ADD CONSTRAINT time_entries_range CHECK (ended_at IS NULL OR (started_at IS NOT NULL AND ended_at >= started_at))');
        DB::statement("CREATE UNIQUE INDEX time_entries_one_running ON time_entries (sub) WHERE source = 'timer' AND ended_at IS NULL");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_running_timer(p_sub text)
            RETURNS TABLE (id text, workspace_id text, task_id text, started_at timestamptz)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT e.id::text, e.workspace_id::text, e.task_id::text, e.started_at
                FROM time_entries e
                WHERE e.sub = p_sub AND e.source = 'timer' AND e.ended_at IS NULL
                LIMIT 1
            $$
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_end_orphan_timer(p_sub text, p_at timestamptz)
            RETURNS text
            LANGUAGE sql VOLATILE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                UPDATE time_entries e
                SET ended_at = greatest(p_at, e.started_at),
                    minutes = least(100000, greatest(1, round(extract(epoch FROM (greatest(p_at, e.started_at) - e.started_at)) / 60)::integer)),
                    updated_at = now()
                WHERE e.sub = p_sub AND e.source = 'timer' AND e.ended_at IS NULL
                  AND NOT EXISTS (SELECT 1 FROM workspace_members m WHERE m.workspace_id = e.workspace_id AND m.sub = p_sub)
                RETURNING e.id::text
            $$
        SQL);

        foreach (['venttask_running_timer(text)', 'venttask_end_orphan_timer(text, timestamptz)'] as $function) {
            DB::statement("REVOKE ALL ON FUNCTION {$function} FROM PUBLIC");
            DB::statement("GRANT EXECUTE ON FUNCTION {$function} TO \"{$app}\"");
        }
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS venttask_end_orphan_timer(text, timestamptz)');
        DB::statement('DROP FUNCTION IF EXISTS venttask_running_timer(text)');
        Schema::dropIfExists('time_entries');
    }
};

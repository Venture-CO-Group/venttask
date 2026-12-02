<?php

declare(strict_types=1);

use App\Modules\Tenancy\Domain\DeletionRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M6.12: the Tasks-owned cross-workspace lookups skip a deleted workspace (same signatures; expand-only):
 *  - a public form of a deleted workspace is one 404 like an unknown token;
 *  - a timer left running there is not shown, and ends like an orphan's (one running timer per person).
 */
return new class extends Migration
{
    public function up(): void
    {
        self::formForToken(' JOIN workspaces w ON w.id = f.workspace_id', ' AND w.deleted_at IS NULL');
        self::runningTimer(' JOIN workspaces w ON w.id = e.workspace_id', ' AND w.deleted_at IS NULL');
        self::endOrphanTimer('(NOT EXISTS (SELECT 1 FROM workspace_members m WHERE m.workspace_id = e.workspace_id AND m.sub = p_sub)
                       OR EXISTS (SELECT 1 FROM workspaces w WHERE w.id = e.workspace_id AND w.deleted_at IS NOT NULL))');
    }

    public function down(): void
    {
        // Before anything changes: re-opening a deleted workspace's public forms and timers is refused.
        DeletionRollbackGuard::refuseWhileDeletedWorkspacesExist();
        self::formForToken('', '');
        self::runningTimer('', '');
        self::endOrphanTimer('NOT EXISTS (SELECT 1 FROM workspace_members m WHERE m.workspace_id = e.workspace_id AND m.sub = p_sub)');
    }

    private static function formForToken(string $join, string $and): void
    {
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION venttask_form_for_token(p_token_hash text)
            RETURNS TABLE (form_id text, workspace_id text, enabled boolean)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS \$\$
                SELECT f.id::text, f.workspace_id::text, f.enabled
                FROM forms f JOIN projects p ON p.id = f.project_id{$join}
                WHERE f.token_hash = p_token_hash AND length(p_token_hash) = 64
                  AND f.deleted_at IS NULL AND p.deleted_at IS NULL{$and}
                LIMIT 1
            \$\$
        SQL);
    }

    private static function runningTimer(string $join, string $and): void
    {
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION venttask_running_timer(p_sub text)
            RETURNS TABLE (id text, workspace_id text, task_id text, started_at timestamptz)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS \$\$
                SELECT e.id::text, e.workspace_id::text, e.task_id::text, e.started_at
                FROM time_entries e{$join}
                WHERE e.sub = p_sub AND e.source = 'timer' AND e.ended_at IS NULL{$and}
                LIMIT 1
            \$\$
        SQL);
    }

    private static function endOrphanTimer(string $orphan): void
    {
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION venttask_end_orphan_timer(p_sub text, p_at timestamptz)
            RETURNS text
            LANGUAGE sql VOLATILE SECURITY DEFINER SET search_path = public, pg_temp
            AS \$\$
                UPDATE time_entries e
                SET ended_at = greatest(p_at, e.started_at),
                    minutes = least(100000, greatest(1, round(extract(epoch FROM (greatest(p_at, e.started_at) - e.started_at)) / 60)::integer)),
                    updated_at = now()
                WHERE e.sub = p_sub AND e.source = 'timer' AND e.ended_at IS NULL
                  AND {$orphan}
                RETURNING e.id::text
            \$\$
        SQL);
    }
};

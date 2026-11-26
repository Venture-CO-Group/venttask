<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $app = DB::connection('pgsql')->getConfig('username');

        /*
         * audit_logs — append-only. A row belongs to a workspace (read by its members' scope) or,
         * with workspace_id NULL, to an account (read only by that account: app.sub). The app role
         * may only INSERT and SELECT; a trigger refuses UPDATE / DELETE for every role.
         * The policies are defence in depth against forgotten scopes, not against application code
         * that names a wrong actor (the scope sets app.sub from the actor it writes). Which roles
         * may *view* audit rows (admins) is an application Policy for the audit screen.
         * Retention (24 months, spec 18) is an owner-level procedure: HUMAN-QUEUE H15.
         */
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('workspace_id', 26)->nullable()->index();
            $table->string('actor_sub', 255);
            $table->string('action', 120);
            $table->string('subject_type', 60)->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->string('request_id', 64)->nullable();
            $table->timestampTz('created_at');
            // No FK to workspaces: the audit trail outlives a deleted workspace (spec 18 retention).
            $table->index(['actor_sub', 'created_at']);
        });

        DB::statement('ALTER TABLE audit_logs ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY audit_logs_read ON audit_logs FOR SELECT USING (
                workspace_id = ANY (venttask_workspace_ids()::bpchar[])
                OR (workspace_id IS NULL AND nullif(current_setting('app.sub', true), '') IS NOT NULL
                    AND actor_sub = current_setting('app.sub', true))
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY audit_logs_append ON audit_logs FOR INSERT WITH CHECK (
                workspace_id = ANY (venttask_workspace_ids()::bpchar[])
                OR (workspace_id IS NULL AND nullif(current_setting('app.sub', true), '') IS NOT NULL
                    AND actor_sub = current_setting('app.sub', true))
            )
        SQL);
        DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON audit_logs FROM \"{$app}\"");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_audit_logs_append_only() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'audit_logs is append-only (% refused)', TG_OP USING ERRCODE = 'insufficient_privilege';
            END
            $$
        SQL);
        DB::statement('CREATE TRIGGER audit_logs_append_only BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION venttask_audit_logs_append_only()');
        DB::statement('CREATE TRIGGER audit_logs_no_truncate BEFORE TRUNCATE ON audit_logs FOR EACH STATEMENT EXECUTE FUNCTION venttask_audit_logs_append_only()');

        // undo_tokens — tenant table (ADR-0005): only the hash of the token is stored.
        Schema::workspaceTable('undo_tokens', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('token_hash', 64)->unique();
            $table->string('sub', 255);
            $table->string('undoable', 255);
            $table->jsonb('payload');
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('undo_tokens');
        DB::statement('DROP TRIGGER IF EXISTS audit_logs_no_truncate ON audit_logs');
        DB::statement('DROP TRIGGER IF EXISTS audit_logs_append_only ON audit_logs');
        Schema::dropIfExists('audit_logs');
        DB::statement('DROP FUNCTION IF EXISTS venttask_audit_logs_append_only()');
    }
};

<?php

declare(strict_types=1);

use App\Modules\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $app = DB::connection('pgsql')->getConfig('username');

        // The request's workspace list. Unset or empty = no workspace = no tenant rows.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_workspace_ids() RETURNS text[]
            LANGUAGE sql STABLE
            AS $$ SELECT coalesce(nullif(current_setting('app.workspace_ids', true), ''), '{}')::text[] $$
        SQL);

        Schema::create('workspaces', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('org_id')->unique();
            $table->string('slug', 64)->unique();
            $table->string('name', 120);
            $table->string('default_locale', 5)->default('en');
            $table->string('plan', 32)->default('free');
            $table->string('created_by_sub', 255)->nullable()->index();
            $table->timestampsTz();
        });
        Rls::enable(DB::connection(), 'workspaces', 'id');

        Schema::create('workspace_members', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->string('role', 16);
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'sub']);
            $table->index('sub');
        });
        DB::statement("ALTER TABLE workspace_members ADD CONSTRAINT workspace_members_role_check CHECK (role IN ('owner', 'admin', 'member', 'guest'))");
        Rls::enable(DB::connection(), 'workspace_members');

        /*
         * Server-side lookups that must see across workspaces before a scope exists. They run as
         * the owner (SECURITY DEFINER, which bypasses the non-forced RLS) and only ever answer
         * about the sub the server passes in — the authenticated account.
         */
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_member_workspaces(p_sub text)
            RETURNS TABLE (workspace_id text, slug text, role text)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT w.id::text, w.slug::text, m.role::text
                FROM workspace_members m JOIN workspaces w ON w.id = m.workspace_id
                WHERE m.sub = p_sub
                ORDER BY w.created_at, w.id
            $$
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_workspaces_for_orgs(p_org_ids text[])
            RETURNS TABLE (org_id text, id text, slug text)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$ SELECT w.org_id::text, w.id::text, w.slug::text FROM workspaces w WHERE w.org_id = ANY (p_org_ids) $$
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_free_workspaces_created_by(p_sub text)
            RETURNS integer
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$ SELECT count(*)::integer FROM workspaces WHERE created_by_sub = p_sub AND plan = 'free' $$
        SQL);

        foreach ([
            'venttask_member_workspaces(text)',
            'venttask_workspaces_for_orgs(text[])',
            'venttask_free_workspaces_created_by(text)',
        ] as $function) {
            DB::statement("REVOKE ALL ON FUNCTION {$function} FROM PUBLIC");
            DB::statement("GRANT EXECUTE ON FUNCTION {$function} TO \"{$app}\"");
        }
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS venttask_free_workspaces_created_by(text)');
        DB::statement('DROP FUNCTION IF EXISTS venttask_workspaces_for_orgs(text[])');
        DB::statement('DROP FUNCTION IF EXISTS venttask_member_workspaces(text)');
        Schema::dropIfExists('workspace_members');
        Schema::dropIfExists('workspaces');
        DB::statement('DROP FUNCTION IF EXISTS venttask_workspace_ids()');
    }
};

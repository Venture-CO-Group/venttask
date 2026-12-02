<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M6.12 (spec 5.1, 18): the owner deletes a workspace. Expand-only: three nullable columns (no table
 * rewrite) and the server-side lookups taught to skip a deleted workspace — same signatures, so the
 * running release keeps working while this deploys.
 *
 *  - deleted_at / deleted_by: from this moment nobody reaches it (404); for 30 days the owner may
 *    export or restore it; then workspaces:purge-deleted erases its rows and files.
 *  - purge_started_at: the erasure has begun (set under a row lock; a restore takes the same lock and
 *    refuses from then on, and the daily job finishes a purge that stopped half-way).
 *  - purged_at: the erasure is done. The row itself stays as a tombstone (org_id, slug, no name), so
 *    the ventSSO organisation it mirrored is never materialised again as a fresh workspace.
 *
 * The Tasks-owned lookups (public form token, running timer) follow in 2027_01_12_000200.
 */
return new class extends Migration
{
    public function up(): void
    {
        $app = (string) DB::connection('pgsql')->getConfig('username');

        DB::statement('ALTER TABLE workspaces ADD COLUMN IF NOT EXISTS deleted_at timestamptz NULL');
        DB::statement('ALTER TABLE workspaces ADD COLUMN IF NOT EXISTS deleted_by varchar(255) NULL');
        DB::statement('ALTER TABLE workspaces ADD COLUMN IF NOT EXISTS purge_started_at timestamptz NULL');
        DB::statement('ALTER TABLE workspaces ADD COLUMN IF NOT EXISTS purged_at timestamptz NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS workspaces_deleted_at ON workspaces (deleted_at) WHERE deleted_at IS NOT NULL');

        // Every request's scope (pages, API, personal routes, realtime, e-mails and pushes via AsMember).
        self::memberWorkspaces('WHERE m.sub = p_sub AND w.deleted_at IS NULL');
        // The free-plan cap counts live workspaces only (a restore checks it again).
        self::freeWorkspaces('AND deleted_at IS NULL');
        // Invitations and the invite link of a deleted workspace lead nowhere.
        self::invitationsFor('WHERE w.deleted_at IS NULL AND ((p_token_hash IS NOT NULL AND i.token_hash = p_token_hash)
                   OR (p_token_hash IS NULL AND lower(i.email) = lower(p_email) AND (p_id IS NULL OR i.id = p_id)))');
        self::inviteLinkFor('AND w.deleted_at IS NULL');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_deleted_workspaces_of(p_sub text)
            RETURNS TABLE (workspace_id text, slug text, name text, plan text, created_by_sub text, deleted_at timestamptz, deleted_by text)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT w.id::text, w.slug::text, w.name::text, w.plan::text, w.created_by_sub::text, w.deleted_at, w.deleted_by::text
                FROM workspace_members m JOIN workspaces w ON w.id = m.workspace_id
                WHERE m.sub = p_sub AND m.role = 'owner' AND w.deleted_at IS NOT NULL
                  AND w.purge_started_at IS NULL AND w.purged_at IS NULL
                ORDER BY w.deleted_at DESC, w.id
            $$
        SQL);

        // The account's memberships in deleted, not yet erased workspaces: the mirror still applies a
        // removal or a demotion from ventSSO to them (never an addition), so a former owner loses the
        // export / restore window with their ownership.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_deleted_memberships_of(p_sub text)
            RETURNS TABLE (workspace_id text, org_id text, role text)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT w.id::text, w.org_id::text, m.role::text
                FROM workspace_members m JOIN workspaces w ON w.id = m.workspace_id
                WHERE m.sub = p_sub AND w.deleted_at IS NOT NULL AND w.purged_at IS NULL
                ORDER BY w.id
            $$
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_deleted_org_ids(p_org_ids text[])
            RETURNS TABLE (org_id text)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$ SELECT w.org_id::text FROM workspaces w WHERE w.org_id = ANY (p_org_ids) AND w.deleted_at IS NOT NULL $$
        SQL);

        foreach (['venttask_deleted_workspaces_of(text)', 'venttask_deleted_memberships_of(text)', 'venttask_deleted_org_ids(text[])'] as $function) {
            DB::statement("REVOKE ALL ON FUNCTION {$function} FROM PUBLIC");
            DB::statement("GRANT EXECUTE ON FUNCTION {$function} TO \"{$app}\"");
        }
    }

    public function down(): void
    {
        // Rolling back would silently bring every deleted (and every erased) workspace back to life.
        if (DB::table('workspaces')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Deleted workspaces exist: rolling back M6.12 would resurrect them. Restore or erase them first.');
        }
        DB::statement('DROP FUNCTION IF EXISTS venttask_deleted_org_ids(text[])');
        DB::statement('DROP FUNCTION IF EXISTS venttask_deleted_memberships_of(text)');
        DB::statement('DROP FUNCTION IF EXISTS venttask_deleted_workspaces_of(text)');
        self::memberWorkspaces('WHERE m.sub = p_sub');
        self::freeWorkspaces('');
        self::invitationsFor('WHERE (p_token_hash IS NOT NULL AND i.token_hash = p_token_hash)
                   OR (p_token_hash IS NULL AND lower(i.email) = lower(p_email) AND (p_id IS NULL OR i.id = p_id))');
        self::inviteLinkFor('');
        DB::statement('DROP INDEX IF EXISTS workspaces_deleted_at');
        DB::statement('ALTER TABLE workspaces DROP COLUMN IF EXISTS purged_at');
        DB::statement('ALTER TABLE workspaces DROP COLUMN IF EXISTS purge_started_at');
        DB::statement('ALTER TABLE workspaces DROP COLUMN IF EXISTS deleted_by');
        DB::statement('ALTER TABLE workspaces DROP COLUMN IF EXISTS deleted_at');
    }

    private static function memberWorkspaces(string $where): void
    {
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION venttask_member_workspaces(p_sub text)
            RETURNS TABLE (workspace_id text, slug text, role text)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS \$\$
                SELECT w.id::text, w.slug::text, m.role::text
                FROM workspace_members m JOIN workspaces w ON w.id = m.workspace_id
                {$where}
                ORDER BY w.created_at, w.id
            \$\$
        SQL);
    }

    private static function freeWorkspaces(string $and): void
    {
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION venttask_free_workspaces_created_by(p_sub text)
            RETURNS integer
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS \$\$ SELECT count(*)::integer FROM workspaces WHERE created_by_sub = p_sub AND plan = 'free' {$and} \$\$
        SQL);
    }

    private static function invitationsFor(string $where): void
    {
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION venttask_invitations_for(p_email text, p_id text, p_token_hash text)
            RETURNS TABLE (id text, workspace_id text, org_id text, slug text, workspace_name text, email text, role text,
                           invited_by text, sso_invitation_id text, project_grants jsonb, status text, expires_at timestamptz)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS \$\$
                SELECT i.id::text, w.id::text, w.org_id::text, w.slug::text, w.name::text, i.email::text, i.role::text,
                       i.invited_by::text, i.sso_invitation_id::text, i.project_grants, i.status::text, i.expires_at
                FROM invitations i JOIN workspaces w ON w.id = i.workspace_id
                {$where}
                ORDER BY i.created_at DESC
                LIMIT 50
            \$\$
        SQL);
    }

    private static function inviteLinkFor(string $and): void
    {
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION venttask_invite_link_for(p_token_hash text)
            RETURNS TABLE (id text, workspace_id text, org_id text, slug text, workspace_name text, allowed_domain text)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS \$\$
                SELECT l.id::text, w.id::text, w.org_id::text, w.slug::text, w.name::text, l.allowed_domain::text
                FROM invite_links l JOIN workspaces w ON w.id = l.workspace_id
                WHERE l.token_hash = p_token_hash AND l.revoked_at IS NULL {$and}
            \$\$
        SQL);
    }
};

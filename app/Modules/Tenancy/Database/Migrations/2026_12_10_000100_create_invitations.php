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
        $app = (string) DB::connection('pgsql')->getConfig('username');

        // spec 5.3: members may invite unless the workspace turns it off.
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->boolean('members_can_invite')->default(true);
        });

        /*
         * spec 5.4: an e-mail invitation. ventTask asks ventSSO to invite (sso_invitation_id);
         * the membership exists only once ventSSO confirms the acceptance. The link carries a
         * token; only its hash is stored. Valid 7 days; one pending invitation per address.
         */
        Schema::workspaceTable('invitations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('email', 254);
            $table->string('role', 16);
            $table->string('locale', 5)->nullable(); // null: the recipient's language, else English
            $table->text('note')->nullable();
            $table->jsonb('project_grants')->default('[]');
            $table->string('invited_by', 255);
            $table->string('sso_invitation_id', 255)->nullable();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('status', 16)->default('pending'); // pending | accepted | declined | revoked
            $table->timestampTz('expires_at');
            $table->timestampTz('sent_at')->nullable();
            $table->string('accepted_by', 255)->nullable();
            $table->timestampsTz();
        });
        DB::statement("CREATE UNIQUE INDEX invitations_one_pending ON invitations (workspace_id, lower(email)) WHERE status = 'pending'");
        DB::statement('CREATE INDEX invitations_email ON invitations (lower(email))');

        // spec 5.4: one active invite link per workspace; joins as Member; optional domain. Looked up by hash.
        Schema::workspaceTable('invite_links', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('token_hash', 64)->unique();
            $table->text('token_encrypted'); // admins copy it again later (APP_KEY-encrypted, never logged)
            $table->string('allowed_domain', 253)->nullable();
            $table->integer('uses')->default(0);
            $table->timestampTz('last_used_at')->nullable();
            $table->string('created_by', 255);
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });
        DB::statement('CREATE UNIQUE INDEX invite_links_one_active ON invite_links (workspace_id) WHERE revoked_at IS NULL');

        /*
         * The invitee is not a member yet, so RLS hides the row from them. These answer only about
         * the token or the (ventSSO-verified) address the server passes in.
         */
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_invitations_for(p_email text, p_id text, p_token_hash text)
            RETURNS TABLE (id text, workspace_id text, org_id text, slug text, workspace_name text, email text, role text,
                           invited_by text, sso_invitation_id text, project_grants jsonb, status text, expires_at timestamptz)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT i.id::text, w.id::text, w.org_id::text, w.slug::text, w.name::text, i.email::text, i.role::text,
                       i.invited_by::text, i.sso_invitation_id::text, i.project_grants, i.status::text, i.expires_at
                FROM invitations i JOIN workspaces w ON w.id = i.workspace_id
                WHERE (p_token_hash IS NOT NULL AND i.token_hash = p_token_hash)
                   OR (p_token_hash IS NULL AND lower(i.email) = lower(p_email) AND (p_id IS NULL OR i.id = p_id))
                ORDER BY i.created_at DESC
                LIMIT 50
            $$
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_invitation_finish(p_id text, p_email text, p_status text, p_sub text)
            RETURNS boolean
            LANGUAGE sql VOLATILE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                UPDATE invitations SET status = p_status, accepted_by = CASE WHEN p_status = 'accepted' THEN p_sub END, updated_at = now()
                WHERE id = p_id AND lower(email) = lower(p_email) AND status = 'pending' AND p_status IN ('accepted', 'declined')
                RETURNING true
            $$
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_invite_link_for(p_token_hash text)
            RETURNS TABLE (id text, workspace_id text, org_id text, slug text, workspace_name text, allowed_domain text)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT l.id::text, w.id::text, w.org_id::text, w.slug::text, w.name::text, l.allowed_domain::text
                FROM invite_links l JOIN workspaces w ON w.id = l.workspace_id
                WHERE l.token_hash = p_token_hash AND l.revoked_at IS NULL
            $$
        SQL);

        foreach (['venttask_invitations_for(text, text, text)', 'venttask_invitation_finish(text, text, text, text)', 'venttask_invite_link_for(text)'] as $function) {
            DB::statement("REVOKE ALL ON FUNCTION {$function} FROM PUBLIC");
            DB::statement("GRANT EXECUTE ON FUNCTION {$function} TO \"{$app}\"");
        }
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS venttask_invite_link_for(text)');
        DB::statement('DROP FUNCTION IF EXISTS venttask_invitation_finish(text, text, text, text)');
        DB::statement('DROP FUNCTION IF EXISTS venttask_invitations_for(text, text, text)');
        Schema::dropIfExists('invite_links');
        Schema::dropIfExists('invitations');
        Schema::table('workspaces', fn (Blueprint $t) => $t->dropColumn('members_can_invite'));
    }
};

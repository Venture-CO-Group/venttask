<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M8.0: an invitation's earlier link hashes (resend makes a new link and the old one stops working).
 * The old link no longer opens the invitation, but an addressed, signed-in person who still clicks it
 * is led to the invitation that replaced it. Hashes only, never the tokens; at most the last five.
 * Additive: a new column with a default and one read-only function.
 */
return new class extends Migration
{
    public function up(): void
    {
        $app = (string) DB::connection('pgsql')->getConfig('username');

        DB::statement("ALTER TABLE invitations ADD COLUMN IF NOT EXISTS previous_token_hashes jsonb NOT NULL DEFAULT '[]'::jsonb");
        DB::statement('CREATE INDEX IF NOT EXISTS invitations_previous_token_hashes ON invitations USING gin (previous_token_hashes)');

        /*
         * Which workspace (slug) and address an old link of an invitation belonged to — current hash or
         * an earlier one, whatever its state. The caller compares the address with the signed-in
         * person's own and leads only them on (like venttask_invitations_for, RLS hides the row).
         */
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_invitation_of_old_link(p_token_hash text)
            RETURNS TABLE (slug text, email text)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT w.slug::text, i.email::text
                FROM invitations i JOIN workspaces w ON w.id = i.workspace_id
                WHERE w.deleted_at IS NULL AND (i.token_hash = p_token_hash OR i.previous_token_hashes @> jsonb_build_array(p_token_hash))
                ORDER BY i.created_at DESC
                LIMIT 1
            $$
        SQL);
        DB::statement('REVOKE ALL ON FUNCTION venttask_invitation_of_old_link(text) FROM PUBLIC');
        DB::statement("GRANT EXECUTE ON FUNCTION venttask_invitation_of_old_link(text) TO \"{$app}\"");
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS venttask_invitation_of_old_link(text)');
        DB::statement('DROP INDEX IF EXISTS invitations_previous_token_hashes');
        DB::statement('ALTER TABLE invitations DROP COLUMN IF EXISTS previous_token_hashes');
    }
};

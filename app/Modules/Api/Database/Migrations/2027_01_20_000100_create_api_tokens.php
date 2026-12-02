<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7.6 (ADR-0020): personal API keys. Expand-only (a new table and a new function).
 *
 * - api_tokens: a tenant table (RLS) — one row per key, owned by one member (owner_sub) in one
 *   workspace. The secret is never stored: its SHA-256 (token_hash, the lookup) and its first 8
 *   characters (prefix, for the list). scopes: ["read"] or ["read","write"]. Every key expires
 *   (at most 365 days, checked by the Action). A revoked or expired row stays 30 days (dimmed in the
 *   list, the audit's subject), then api-tokens:prune deletes it.
 * - venttask_api_token_for(): a Bearer request arrives before any workspace scope, so RLS hides the
 *   key from the app role. This owner-role function answers ONLY for the exact hash passed in and only
 *   while the key is live (not revoked, not expired — at the application's clock
 *   p_now, which can only make a key expire sooner than the database's own now(), never later), returning just
 *   what the server checks next.
 */
return new class extends Migration
{
    public function up(): void
    {
        $app = (string) DB::connection('pgsql')->getConfig('username');

        Schema::workspaceTable('api_tokens', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('owner_sub', 255);
            $table->string('name', 60);
            $table->char('prefix', 8);
            $table->char('token_hash', 64)->unique();
            $table->jsonb('scopes');
            $table->timestampTz('expires_at');
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->string('revoked_by', 255)->nullable();
            $table->timestampsTz();
            $table->index(['workspace_id', 'owner_sub']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE api_tokens ADD CONSTRAINT api_tokens_scopes_known
            CHECK (scopes = '["read"]'::jsonb OR scopes = '["read", "write"]'::jsonb)
        SQL);
        DB::statement("ALTER TABLE api_tokens ADD CONSTRAINT api_tokens_prefix_shape CHECK (prefix LIKE 'vtk\\_%')");
        DB::statement('ALTER TABLE api_tokens ADD CONSTRAINT api_tokens_expires_after_created CHECK (expires_at > created_at)');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_api_token_for(p_token_hash text, p_now timestamptz)
            RETURNS TABLE (id text, workspace_id text, owner_sub text, scopes jsonb, last_used_at timestamptz)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT t.id::text, t.workspace_id::text, t.owner_sub, t.scopes, t.last_used_at
                FROM api_tokens t
                WHERE t.token_hash = p_token_hash AND length(p_token_hash) = 64
                  AND t.revoked_at IS NULL AND t.expires_at > greatest(p_now, now())
                LIMIT 1
            $$
        SQL);
        DB::statement('REVOKE ALL ON FUNCTION venttask_api_token_for(text, timestamptz) FROM PUBLIC');
        DB::statement("GRANT EXECUTE ON FUNCTION venttask_api_token_for(text, timestamptz) TO \"{$app}\"");
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS venttask_api_token_for(text, timestamptz)');
        Schema::dropIfExists('api_tokens');
    }
};

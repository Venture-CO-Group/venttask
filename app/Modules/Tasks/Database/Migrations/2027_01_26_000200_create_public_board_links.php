<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7.9 (ADR-0023; Figma 167:26634). Expand-only: a new table and a new function.
 *
 * - public_board_links: a project's read-only public link. The token (32 random bytes, base64url)
 *   is kept as its SHA-256 (the lookup) and an APP_KEY-encrypted copy (the project admin copies it
 *   again — ADR-0017; the form-link precedent), never in clear. One live link per project (partial
 *   unique index); a regenerated or turned-off link is revoked in place and stays a few minutes for
 *   its Undo, then it is pruned. options: show_assignees (off by default; initials only), show_due,
 *   show_labels. The row goes with its project (and workspace) — erasure and deletion need nothing more.
 * - venttask_board_for_token(): the public page is outside every workspace, so RLS hides the link
 *   from the app role. This owner-role function answers ONLY for the exact hash passed in, and only
 *   while the link is live, its project neither private nor archived nor in the trash, its workspace
 *   not deleted and the workspace's switch on; it returns the ids and the options — nothing else.
 */
return new class extends Migration
{
    public function up(): void
    {
        $app = (string) DB::connection('pgsql')->getConfig('username');

        Schema::workspaceTable('public_board_links', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->jsonb('options')->default('{"show_assignees": false, "show_due": true, "show_labels": true}');
            $table->unsignedInteger('version')->default(1);
            $table->string('created_by', 255);
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->index(['project_id', 'revoked_at']);
        });
        DB::statement('CREATE UNIQUE INDEX public_board_links_one_live ON public_board_links (project_id) WHERE revoked_at IS NULL');
        DB::statement("ALTER TABLE public_board_links ADD CONSTRAINT public_board_links_options_shape CHECK (jsonb_typeof(options) = 'object' AND octet_length(options::text) <= 256)");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_board_for_token(p_token_hash text)
            RETURNS TABLE (link_id text, workspace_id text, project_id text, options jsonb)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT l.id::text, l.workspace_id::text, l.project_id::text, l.options
                FROM public_board_links l
                JOIN projects p ON p.id = l.project_id
                JOIN workspaces w ON w.id = l.workspace_id
                WHERE l.token_hash = p_token_hash AND length(p_token_hash) = 64
                  AND l.revoked_at IS NULL
                  AND p.visibility = 'workspace' AND p.deleted_at IS NULL AND p.archived_at IS NULL
                  AND w.deleted_at IS NULL AND w.public_board_links
                LIMIT 1
            $$
        SQL);
        DB::statement('REVOKE ALL ON FUNCTION venttask_board_for_token(text) FROM PUBLIC');
        DB::statement("GRANT EXECUTE ON FUNCTION venttask_board_for_token(text) TO \"{$app}\"");
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS venttask_board_for_token(text)');
        Schema::dropIfExists('public_board_links');
    }
};

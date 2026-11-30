<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.6 part B, E3 (spec 23.6; Figma 145:23561, 145:24047 + dev notes). Expand-only.
 *
 * - forms: a project's public forms. The questions (jsonb) map to task fields; the public link's
 *   token is stored as its SHA-256 (lookup) and APP_KEY-encrypted (so the editor can show and copy
 *   it again — the invite_links precedent); never in plain text. Paused = enabled false; a new
 *   token replaces the old hash (the old link is gone). Soft-deleted for the Undo.
 * - form_submissions: one row per accepted response — the task it created and the submitter's
 *   name and e-mail — personal data: kept while the task exists, cleared by forms:prune
 *   after the retention period. client_key makes a double submit idempotent.
 * - venttask_form_for_token(): the public page is outside every workspace, so RLS hides the form
 *   from the app role. This owner-role function answers ONLY for the exact hash passed in and
 *   returns only the two ids the server needs (plus the paused flag) — nothing else crosses.
 */
return new class extends Migration
{
    public function up(): void
    {
        $app = (string) DB::connection('pgsql')->getConfig('username');

        Schema::workspaceTable('forms', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->ulid('section_id')->nullable();
            $table->string('assignee_sub', 255)->nullable();
            $table->string('name', 120);
            $table->text('intro')->nullable();
            $table->jsonb('questions');
            $table->boolean('allow_files')->default(false);
            $table->boolean('notify_followers')->default(true);
            $table->boolean('send_receipt')->default(false);
            $table->boolean('enabled')->default(true);
            $table->char('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->unsignedInteger('version')->default(1);
            $table->string('created_by', 255);
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->timestampsTz();
            $table->index(['project_id', 'created_at']);
        });
        Schema::table('forms', fn (Blueprint $table) => $table->foreign('section_id')->references('id')->on('sections')->nullOnDelete());
        DB::statement('ALTER TABLE forms ADD CONSTRAINT forms_questions_small CHECK (octet_length(questions::text) <= 32000)');

        Schema::workspaceTable('form_submissions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('form_id')->constrained('forms')->cascadeOnDelete();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('client_key', 64);
            $table->string('reference', 16);
            $table->string('submitter_name', 120)->nullable();
            $table->string('submitter_email', 254)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['form_id', 'client_key']);
            $table->index('task_id');
            $table->index('created_at');
        });

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_form_for_token(p_token_hash text)
            RETURNS TABLE (form_id text, workspace_id text, enabled boolean)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT f.id::text, f.workspace_id::text, f.enabled
                FROM forms f JOIN projects p ON p.id = f.project_id
                WHERE f.token_hash = p_token_hash AND length(p_token_hash) = 64
                  AND f.deleted_at IS NULL AND p.deleted_at IS NULL
                LIMIT 1
            $$
        SQL);
        DB::statement('REVOKE ALL ON FUNCTION venttask_form_for_token(text) FROM PUBLIC');
        DB::statement("GRANT EXECUTE ON FUNCTION venttask_form_for_token(text) TO \"{$app}\"");
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS venttask_form_for_token(text)');
        Schema::dropIfExists('form_submissions');
        Schema::dropIfExists('forms');
    }
};

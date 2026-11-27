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
         * spec 8.2: comments on a task — Tiptap JSON checked against the allowlist (RichText), with
         * its plain text for search. Edited and deleted ones keep their place ("edited", "deleted");
         * a deleted comment loses its body. One may be pinned to the top of the panel.
         */
        Schema::workspaceTable('comments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('author_sub', 255);
            $table->jsonb('body')->nullable();
            $table->text('body_text')->nullable();
            $table->timestampTz('edited_at')->nullable();
            $table->timestampTz('pinned_at')->nullable();
            $table->string('pinned_by', 255)->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            $table->index(['task_id', 'created_at']);
        });

        // Emoji reactions: one of each emoji per person per comment.
        Schema::workspaceTable('comment_reactions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('comment_id')->constrained('comments')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->string('emoji', 16);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['comment_id', 'sub', 'emoji']);
        });

        // Who a comment mentions (notifications in M2.3; followers).
        Schema::workspaceTable('mentions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('comment_id')->constrained('comments')->cascadeOnDelete();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['comment_id', 'sub']);
            $table->index(['sub', 'created_at']);
        });

        /*
         * spec 15.2: activities — append-only. Every change of a task as a line of its timeline
         * (who, what, from what to what, when). The app may only add and read; a trigger refuses
         * UPDATE for every role. Rows go with their task when it is purged from the trash (30 days).
         */
        Schema::workspaceTable('activities', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('actor_sub', 255);
            $table->string('kind', 64);
            $table->jsonb('data')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['task_id', 'created_at']);
        });
        DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON activities FROM \"{$app}\"");
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_activities_append_only() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'activities is append-only (% refused)', TG_OP USING ERRCODE = 'insufficient_privilege';
            END
            $$
        SQL);
        DB::statement('CREATE TRIGGER activities_append_only BEFORE UPDATE ON activities FOR EACH ROW EXECUTE FUNCTION venttask_activities_append_only()');
    }

    public function down(): void
    {
        Schema::dropIfExists('activities');
        DB::statement('DROP FUNCTION IF EXISTS venttask_activities_append_only()');
        Schema::dropIfExists('mentions');
        Schema::dropIfExists('comment_reactions');
        Schema::dropIfExists('comments');
    }
};

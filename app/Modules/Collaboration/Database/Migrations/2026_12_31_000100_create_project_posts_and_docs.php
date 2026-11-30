<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.6 part A (spec 23.6 E1, E2; Figma 144:23287, 144:23628). Expand-only — nothing is dropped and
 * no row changes:
 * - project_posts: a project's messages (allowlisted Tiptap JSON, as comments); a deleted one stays
 *   (deleted_at) for the Undo; pinned by a project admin.
 * - post_reactions: the fixed emoji set, once per person and emoji.
 * - comments: a reply to a post is a comment with post_id instead of task_id. task_id becomes
 *   nullable and a CHECK says exactly one of them is set. Every existing row has a task_id, so the
 *   check is added NOT VALID and then validated (a read-only scan, no rewrite).
 * - project_docs: the wiki's pages, two levels (parent_id; the depth is the action's rule), ordered
 *   by position among their siblings; version for If-Match; deleted_at for the Undo.
 * - project_doc_versions: every save, the last 50 per page (older ones are pruned on save).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('project_posts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('author_sub', 255);
            $table->jsonb('body');
            $table->text('body_text');
            $table->timestampTz('pinned_at')->nullable();
            $table->string('pinned_by', 255)->nullable();
            $table->timestampTz('edited_at')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            $table->index(['project_id', 'created_at']);
        });
        DB::statement('ALTER TABLE project_posts ADD CONSTRAINT project_posts_body_small CHECK (octet_length(body::text) <= 200000)');

        Schema::workspaceTable('post_reactions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('post_id')->constrained('project_posts')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->string('emoji', 16);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['post_id', 'sub', 'emoji']);
        });

        Schema::table('comments', function (Blueprint $table): void {
            $table->foreignUlid('post_id')->nullable()->constrained('project_posts')->cascadeOnDelete();
            $table->index(['post_id', 'created_at']);
        });
        DB::statement('ALTER TABLE comments ALTER COLUMN task_id DROP NOT NULL');
        DB::statement('ALTER TABLE comments ADD CONSTRAINT comments_one_parent CHECK (num_nonnulls(task_id, post_id) = 1) NOT VALID');
        DB::statement('ALTER TABLE comments VALIDATE CONSTRAINT comments_one_parent');

        Schema::workspaceTable('project_docs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->ulid('parent_id')->nullable();
            $table->string('title', 200);
            $table->jsonb('body');
            $table->text('body_text');
            $table->unsignedInteger('position')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->string('created_by', 255);
            $table->string('updated_by', 255);
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->timestampsTz();
            $table->index(['project_id', 'parent_id', 'position']);
        });
        // Self-reference after the table (and its primary key) exist.
        Schema::table('project_docs', fn (Blueprint $table) => $table->foreign('parent_id')->references('id')->on('project_docs')->cascadeOnDelete());
        DB::statement('ALTER TABLE project_docs ADD CONSTRAINT project_docs_body_small CHECK (octet_length(body::text) <= 200000)');
        DB::statement('ALTER TABLE project_docs ADD CONSTRAINT project_docs_not_own_parent CHECK (parent_id IS NULL OR parent_id <> id)');

        Schema::workspaceTable('project_doc_versions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('doc_id')->constrained('project_docs')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('title', 200);
            $table->jsonb('body');
            $table->string('author_sub', 255);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['doc_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_doc_versions');
        Schema::dropIfExists('project_docs');
        DB::statement('ALTER TABLE comments DROP CONSTRAINT IF EXISTS comments_one_parent');
        Schema::table('comments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('post_id');
        });
        Schema::dropIfExists('post_reactions');
        Schema::dropIfExists('project_posts');
    }
};

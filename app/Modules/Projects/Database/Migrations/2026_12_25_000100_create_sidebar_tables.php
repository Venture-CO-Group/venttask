<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.1 (spec 23.1 N3, N4; Figma 136:17418): the sidebar.
 * - project_folders: workspace-level, managed by owners and admins; a project sits in at most one
 *   (projects.folder_id, emptied when the folder goes).
 * - favorites: a person's starred projects, in their own order.
 * - sidebar_preferences: a person's project and folder order and collapsed folders (one row each).
 * All three are tenant tables (workspace_id + RLS). Expand-only: projects.folder_id is nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('project_folders', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name', 80);
            $table->unsignedInteger('position')->default(0);
            $table->string('created_by', 255);
            $table->timestampsTz();
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->foreignUlid('folder_id')->nullable()->constrained('project_folders')->nullOnDelete();
            $table->index('folder_id');
        });

        // Personal data (a person's choices): goes with the workspace and the project (cascade).
        Schema::workspaceTable('favorites', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->unsignedInteger('position')->default(0);
            $table->timestampTz('created_at')->nullable();
            $table->unique(['project_id', 'sub']);
            $table->index(['workspace_id', 'sub']);
        });

        Schema::workspaceTable('sidebar_preferences', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('sub', 255);
            $table->jsonb('preferences');
            $table->timestampsTz();
            $table->unique(['workspace_id', 'sub']);
        });
        DB::statement('ALTER TABLE sidebar_preferences ADD CONSTRAINT sidebar_preferences_small CHECK (octet_length(preferences::text) <= 32768)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sidebar_preferences');
        Schema::dropIfExists('favorites');
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('folder_id');
        });
        Schema::dropIfExists('project_folders');
    }
};

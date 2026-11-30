<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.3 part A (spec 23.3 N1, N2, N6; Figma 140:20912, 139:19947, 140:21393). Expand-only.
 * - projects.status: the latest status update's status (null until the first one).
 * - projects.status_reminders: the weekly "post a status update" reminder to the project's admins.
 * - projects.card_defaults: the admin's card appearance for everyone (a person may override it).
 * - view_preferences.board: a person's swimlanes and card appearance. Its own column with its own
 *   2 KB check: the largest valid `preferences` document already fills most of its 4 KB check, and
 *   loosening that check would mean dropping it.
 * - project_status_updates: the history; a deleted one stays (deleted_at) for the Undo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->string('status', 16)->nullable();
            $table->boolean('status_reminders')->default(true);
            $table->jsonb('card_defaults')->nullable();
        });
        DB::statement("ALTER TABLE projects ADD CONSTRAINT projects_status CHECK (status IN ('on_track', 'at_risk', 'off_track', 'on_hold', 'complete'))");
        DB::statement('ALTER TABLE projects ADD CONSTRAINT projects_card_defaults_small CHECK (octet_length(card_defaults::text) <= 1024)');

        Schema::table('view_preferences', function (Blueprint $table): void {
            $table->jsonb('board')->nullable();
        });
        DB::statement('ALTER TABLE view_preferences ADD CONSTRAINT view_preferences_board_small CHECK (octet_length(board::text) <= 2048)');

        Schema::workspaceTable('project_status_updates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('status', 16);
            $table->jsonb('body');
            $table->string('author_sub', 255);
            $table->timestampTz('edited_at')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->timestampsTz();
            $table->index(['project_id', 'created_at']);
        });
        DB::statement("ALTER TABLE project_status_updates ADD CONSTRAINT project_status_updates_status CHECK (status IN ('on_track', 'at_risk', 'off_track', 'on_hold', 'complete'))");
        DB::statement('ALTER TABLE project_status_updates ADD CONSTRAINT project_status_updates_body_small CHECK (octet_length(body::text) <= 200000)');
    }

    public function down(): void
    {
        Schema::dropIfExists('project_status_updates');
        DB::statement('ALTER TABLE view_preferences DROP CONSTRAINT IF EXISTS view_preferences_board_small');
        Schema::table('view_preferences', function (Blueprint $table): void {
            $table->dropColumn('board');
        });
        DB::statement('ALTER TABLE projects DROP CONSTRAINT IF EXISTS projects_card_defaults_small');
        DB::statement('ALTER TABLE projects DROP CONSTRAINT IF EXISTS projects_status');
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn(['status', 'status_reminders', 'card_defaults']);
        });
    }
};

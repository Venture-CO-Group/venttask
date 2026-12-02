<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7.3 (Figma 167:26610): saved views per project. Expand-only: a new tenant table (RLS via
 * Schema::workspaceTable), nothing existing changes. A personal view (shared = false) is its owner's
 * only; a shared one every project viewer reads. owner_sub is nullable for a shared view whose author
 * was erased (spec 18); a personal view always has its owner. config is the closed shape the API
 * validates (filter, sort, group, swimlanes, card fields, columns, zoom), at most 16 KB. The types
 * table and timeline are allowed already (M7.4, M7.5) though the API does not accept them yet. A
 * deleted view stays (deleted_at) until its Undo; the default view stays in view_preferences.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('saved_views', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('owner_sub', 255)->nullable();
            $table->string('name', 60);
            $table->string('view_type', 16);
            $table->jsonb('config');
            $table->boolean('shared')->default(false);
            $table->string('position', 255)->collation('C');
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            $table->timestampTz('deleted_at')->nullable();
            $table->index(['project_id', 'shared', 'position']);
            $table->index('owner_sub');
        });
        DB::statement('ALTER TABLE saved_views ADD CONSTRAINT saved_views_name CHECK (char_length(btrim(name)) BETWEEN 1 AND 60)');
        DB::statement("ALTER TABLE saved_views ADD CONSTRAINT saved_views_view_type CHECK (view_type IN ('list', 'board', 'calendar', 'table', 'timeline'))");
        DB::statement("ALTER TABLE saved_views ADD CONSTRAINT saved_views_config_small CHECK (jsonb_typeof(config) = 'object' AND octet_length(config::text) <= 16384)");
        DB::statement('ALTER TABLE saved_views ADD CONSTRAINT saved_views_personal_owner CHECK (shared OR owner_sub IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_views');
    }
};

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
        // UI/UX plan 5.4: a column's WIP limit only colours its badge; it never blocks.
        Schema::table('sections', function (Blueprint $table): void {
            $table->unsignedSmallInteger('wip_limit')->nullable();
        });

        // Filter / sort / group per person and per project (M1.2), the board's scroll position too.
        // Personal data (a person's choices, other people's subs in filter.assignees): goes with the
        // workspace and the project (cascade); deleting a member's rows on removal is M3.1 (TODO
        // HUMAN-QUEUE H19), an account's on erasure with the ventSSO GDPR flow.
        Schema::workspaceTable('view_preferences', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->jsonb('preferences');
            $table->timestampsTz();
            $table->unique(['project_id', 'sub']);
        });
        DB::statement('ALTER TABLE view_preferences ADD CONSTRAINT view_preferences_small CHECK (octet_length(preferences::text) <= 4096)');
    }

    public function down(): void
    {
        Schema::dropIfExists('view_preferences');
        Schema::table('sections', function (Blueprint $table): void {
            $table->dropColumn('wip_limit');
        });
    }
};

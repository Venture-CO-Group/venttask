<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.1 U2 (spec 23.1, Figma 137:18054): what a person opened last in a workspace — tasks and
 * projects. Ids only (no titles): what is shown is read, and checked for visibility, at read time.
 * A tenant table (workspace_id + RLS); a few rows per person (pruned on write).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('recent_items', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('sub', 255);
            $table->string('item_type', 16);
            $table->char('item_id', 26);
            $table->timestampTz('opened_at');
            $table->unique(['workspace_id', 'sub', 'item_type', 'item_id']);
            $table->index(['workspace_id', 'sub', 'opened_at']);
        });
        DB::statement("ALTER TABLE recent_items ADD CONSTRAINT recent_items_type CHECK (item_type in ('task', 'project'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('recent_items');
    }
};

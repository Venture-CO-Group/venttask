<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7.2 (a): the relaxing step on its own — the old CHECK (task, project) goes, so a doc row can be
 * written. No row changes; recent_items_type_v2 (validated) keeps the column closed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE recent_items DROP CONSTRAINT IF EXISTS recent_items_type');
    }

    public function down(): void
    {
        // Back to the narrower rule without touching rows (a down never deletes doc rows).
        DB::statement("ALTER TABLE recent_items ADD CONSTRAINT recent_items_type CHECK (item_type IN ('task', 'project')) NOT VALID");
    }
};

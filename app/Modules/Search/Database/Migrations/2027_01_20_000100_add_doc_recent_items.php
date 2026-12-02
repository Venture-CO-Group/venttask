<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7.2 (a): a project doc is "recently opened" too (⌘K Recent, My Day's Jump back in). Expand-only:
 * the wider CHECK is added NOT VALID here (no scan under the lock); the next migration validates
 * it and the one after drops the narrower one (the relaxing step, named in the review).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE recent_items ADD CONSTRAINT recent_items_type_v2 CHECK (item_type IN ('task', 'project', 'doc')) NOT VALID");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE recent_items DROP CONSTRAINT IF EXISTS recent_items_type_v2');
    }
};

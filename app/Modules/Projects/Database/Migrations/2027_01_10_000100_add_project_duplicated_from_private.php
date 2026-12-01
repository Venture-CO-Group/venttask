<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Closing review (security #3, rule 2): a copy made from a private project stays private — this flag
 * says so (UpdateProject refuses visibility=workspace on it). Expand-only: a new column with a
 * constant default (no table rewrite); existing projects are not copies of anything (false).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE projects ADD COLUMN IF NOT EXISTS duplicated_from_private boolean NOT NULL DEFAULT false');
    }

    public function down(): void
    {
        // Kept: dropping it would let a private copy be opened to the workspace (no destructive down).
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7 closing (spec 18): an erased account's public board links keep working but lose the creator,
 * so the column becomes nullable (no data changes; expand-only).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public_board_links ALTER COLUMN created_by DROP NOT NULL');
    }

    public function down(): void
    {
        // Not restored: rows of erased accounts have no creator any more.
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Final M6 review (S8): an erased account's AI request rows keep their counts but lose the sub,
 * so the column becomes nullable (no data changes; expand-only).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE ai_requests ALTER COLUMN sub DROP NOT NULL');
    }

    public function down(): void
    {
        // Not restored: rows of erased accounts have no sub any more.
    }
};

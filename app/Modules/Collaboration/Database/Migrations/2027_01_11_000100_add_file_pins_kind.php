<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M6.11 — H66 (1), owner decision 2026-12-01 (Figma 159:26541): a proofing pin's kind — a note
 * (accent while open), changes needed (danger) or a question (info); resolved stays its own state.
 * Expand-only: a NOT NULL column with a constant default (PostgreSQL 11+: metadata only, no table
 * rewrite; every existing pin reads as a note), and its CHECK added NOT VALID here, validated in the
 * next migration (a read-only scan under SHARE UPDATE EXCLUSIVE).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE file_pins ADD COLUMN IF NOT EXISTS kind varchar(16) NOT NULL DEFAULT 'note'");
        DB::statement("ALTER TABLE file_pins ADD CONSTRAINT file_pins_kind CHECK (kind IN ('note', 'changes', 'question')) NOT VALID");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE file_pins DROP CONSTRAINT IF EXISTS file_pins_kind');
        DB::statement('ALTER TABLE file_pins DROP COLUMN IF EXISTS kind');
    }
};

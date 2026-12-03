<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M7.12 (ADR-0025, Figma 167:26642 "Inserted as comment"): a comment a person inserted from an AI
 * summary carries an "AI-assisted" marker. Expand only: a boolean with a constant default (no table
 * rewrite; every existing comment reads false, which it was), behind a short lock_timeout.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE comments ADD COLUMN IF NOT EXISTS ai_assisted boolean NOT NULL DEFAULT false');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE comments DROP COLUMN IF EXISTS ai_assisted');
    }
};

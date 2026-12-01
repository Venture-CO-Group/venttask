<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M6.10 (Figma 155:26096, dev note 3 of 155:26242): a finished Pomodoro focus round is booked as a
 * time entry with source "pomodoro". Widening only: the CHECK grows by one value (a new, wider
 * constraint first — NOT VALID, then validated — and only then the old one goes); no row changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE time_entries ADD CONSTRAINT time_entries_source_v2 CHECK (source IN ('timer', 'manual', 'import', 'pomodoro')) NOT VALID");
        DB::statement('ALTER TABLE time_entries VALIDATE CONSTRAINT time_entries_source_v2');
        DB::statement('ALTER TABLE time_entries DROP CONSTRAINT IF EXISTS time_entries_source');
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE time_entries ADD CONSTRAINT time_entries_source CHECK (source IN ('timer', 'manual', 'import')) NOT VALID");
        DB::statement('ALTER TABLE time_entries DROP CONSTRAINT IF EXISTS time_entries_source_v2');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M6.10 (Figma 154:25930): a person's working days in this workspace, beside the hours per week.
 * A bit mask of ISO weekdays (Monday = 1 … Sunday = 64); the default 31 is Monday–Friday, what the
 * Workload assumed so far. Expand only: a new column with a default and a CHECK, nothing rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('member_capacity', function (Blueprint $table): void {
            $table->smallInteger('working_days')->default(31);
        });
        DB::statement('ALTER TABLE member_capacity ADD CONSTRAINT member_capacity_working_days CHECK (working_days BETWEEN 1 AND 127)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE member_capacity DROP CONSTRAINT IF EXISTS member_capacity_working_days');
        Schema::table('member_capacity', fn (Blueprint $table) => $table->dropColumn('working_days'));
    }
};

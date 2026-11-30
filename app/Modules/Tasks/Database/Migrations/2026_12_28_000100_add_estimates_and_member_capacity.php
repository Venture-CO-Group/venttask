<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.3 part B (spec 23.3 N8, N9; Figma 141:21436, 141:21924). Expand-only.
 * - tasks.estimate_minutes: T5's estimate. The Workload's hours mode reads it now; its UI and API
 *   write belong to M6.4 (spec 23.4) — until then it stays null and the Workload counts tasks.
 * - member_capacity: a person's hours per week in this workspace (default 40 when there is no row);
 *   the Workload subtracts their out-of-office days from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->integer('estimate_minutes')->nullable();
        });
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT tasks_estimate_minutes CHECK (estimate_minutes IS NULL OR estimate_minutes BETWEEN 0 AND 100000)');

        Schema::workspaceTable('member_capacity', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('sub', 255);
            $table->smallInteger('hours_per_week');
            $table->string('updated_by', 255);
            $table->timestampsTz();
            $table->unique(['workspace_id', 'sub']);
        });
        DB::statement('ALTER TABLE member_capacity ADD CONSTRAINT member_capacity_hours CHECK (hours_per_week BETWEEN 0 AND 168)');
    }

    public function down(): void
    {
        Schema::dropIfExists('member_capacity');
        DB::statement('ALTER TABLE tasks DROP CONSTRAINT IF EXISTS tasks_estimate_minutes');
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropColumn('estimate_minutes');
        });
    }
};

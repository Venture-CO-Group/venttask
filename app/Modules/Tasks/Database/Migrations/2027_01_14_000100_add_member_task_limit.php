<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M6.13 (owner, 2026-12-01; H54 (3)): an optional weekly task limit per person — the Workload's
 * overload signal in task-count mode. Expand only: a nullable column (empty = no signal, today's
 * behaviour) and its CHECK added NOT VALID (no table scan under lock); validated in the next migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE member_capacity ADD COLUMN IF NOT EXISTS task_limit smallint NULL');
        DB::statement('ALTER TABLE member_capacity ADD CONSTRAINT member_capacity_task_limit CHECK (task_limit IS NULL OR task_limit BETWEEN 1 AND 999) NOT VALID');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE member_capacity DROP CONSTRAINT IF EXISTS member_capacity_task_limit');
        DB::statement('ALTER TABLE member_capacity DROP COLUMN IF EXISTS task_limit');
    }
};

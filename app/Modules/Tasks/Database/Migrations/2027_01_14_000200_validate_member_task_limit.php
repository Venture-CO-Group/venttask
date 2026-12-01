<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/* M6.13 (H54 (3)): the task limit's CHECK, validated apart from the lock that added it. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE member_capacity VALIDATE CONSTRAINT member_capacity_task_limit');
    }

    public function down(): void
    {
        // Nothing to undo: a validated constraint goes with the previous migration's down().
    }
};

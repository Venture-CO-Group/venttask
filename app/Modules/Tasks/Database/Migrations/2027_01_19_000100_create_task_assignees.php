<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M7.2a (ADR-0027): a task's assignees, in order — position 0 is the primary, which stays mirrored
 * in tasks.assignee_sub (the /v1 `assignee_sub` keeps its meaning). Expand only: a new tenant table
 * with RLS; the rows for today's assignees are backfilled by the next migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('task_assignees', function (Blueprint $table): void {
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->smallInteger('position');
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['task_id', 'sub']);
            $table->unique(['task_id', 'position']);
            // "Assigned to me", My Day, the Workload: every task of one person.
            $table->index(['sub', 'task_id']);
        });
        // At most 20 assignees per task (owner, 2026-12-02): positions 0..19, dense.
        DB::statement('ALTER TABLE task_assignees ADD CONSTRAINT task_assignees_position CHECK (position BETWEEN 0 AND 19)');
    }

    public function down(): void
    {
        Schema::dropIfExists('task_assignees');
    }
};

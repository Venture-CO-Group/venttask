<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.2 (spec 23.2 T2, T3, T4, T1, T7, T8). Expand-only: every new column is nullable or has a default.
 * - tasks.type: task | milestone | approval; approval_status only on an approval (pending → a decision).
 * - tasks.follow_up_of: the task this one follows up (emptied when that one is purged).
 * - tasks.cover_file_id: a clean image attachment of the task shown on its board card.
 * - start_on <= due_on: NOT VALID, so rows written before are not checked (nothing is rewritten or lost);
 *   every new write is.
 * - task_reminders: a person's own reminders on a task, remind_at in UTC; `auto` rows are the
 *   "before the due date" reminders the scheduler adds (one per task, person and moment).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->string('type', 16)->default('task');
            $table->string('approval_status', 24)->nullable();
            $table->char('follow_up_of', 26)->nullable();
            $table->foreignUlid('cover_file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->index('follow_up_of');
        });
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT tasks_follow_up_of FOREIGN KEY (follow_up_of) REFERENCES tasks (id) ON DELETE SET NULL');
        DB::statement("ALTER TABLE tasks ADD CONSTRAINT tasks_type CHECK (type IN ('task', 'milestone', 'approval'))");
        DB::statement("ALTER TABLE tasks ADD CONSTRAINT tasks_approval_status CHECK (approval_status IN ('pending', 'approved', 'changes_requested', 'rejected'))");
        DB::statement("ALTER TABLE tasks ADD CONSTRAINT tasks_approval_status_kind CHECK ((type = 'approval') = (approval_status IS NOT NULL))");
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT tasks_start_before_due CHECK (start_on IS NULL OR due_on IS NULL OR start_on <= due_on) NOT VALID');

        Schema::workspaceTable('task_reminders', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->timestampTz('remind_at');
            $table->string('state', 16)->default('pending');
            $table->boolean('auto')->default(false);
            $table->timestampTz('notified_at')->nullable();
            $table->timestampsTz();
            $table->index(['task_id', 'sub']);
        });
        DB::statement("ALTER TABLE task_reminders ADD CONSTRAINT task_reminders_state CHECK (state IN ('pending', 'done', 'dismissed'))");
        // What the scheduler reads every minute: the pending reminders not yet told.
        DB::statement("CREATE INDEX task_reminders_due ON task_reminders (remind_at) WHERE state = 'pending' AND notified_at IS NULL");
        // One automatic reminder per task, person and moment: a rerun of the scheduler adds none.
        DB::statement('CREATE UNIQUE INDEX task_reminders_auto_once ON task_reminders (task_id, sub, remind_at) WHERE auto');
    }

    public function down(): void
    {
        Schema::dropIfExists('task_reminders');
        DB::statement('ALTER TABLE tasks DROP CONSTRAINT IF EXISTS tasks_start_before_due');
        DB::statement('ALTER TABLE tasks DROP CONSTRAINT IF EXISTS tasks_approval_status_kind');
        DB::statement('ALTER TABLE tasks DROP CONSTRAINT IF EXISTS tasks_approval_status');
        DB::statement('ALTER TABLE tasks DROP CONSTRAINT IF EXISTS tasks_type');
        DB::statement('ALTER TABLE tasks DROP CONSTRAINT IF EXISTS tasks_follow_up_of');
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cover_file_id');
            $table->dropIndex(['follow_up_of']);
            $table->dropColumn(['type', 'approval_status', 'follow_up_of']);
        });
    }
};

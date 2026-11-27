<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // spec 8.4: the rule is a subset of RRULE (RFC 5545), e.g. FREQ=WEEKLY;BYDAY=WE.
        Schema::table('tasks', function (Blueprint $table): void {
            $table->string('recurrence', 120)->nullable();
        });

        /*
         * spec 8.4: the next instance is created when the task is completed — once per occurrence.
         * dedupe_key = recur:{task_id}:{occurrence_date}: a double click or a retried request finds
         * the row and creates nothing.
         */
        Schema::workspaceTable('task_recurrences', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->date('occurrence_on');
            $table->foreignUlid('next_task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->string('dedupe_key', 80)->unique();
            $table->timestampTz('created_at')->useCurrent();
        });

        // spec 8.1: "waits on" — the task is blocked by another; a mark, no scheduling logic.
        Schema::workspaceTable('task_dependencies', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignUlid('blocker_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('created_by', 255);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['task_id', 'blocker_id']);
            $table->index('blocker_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_dependencies');
        Schema::dropIfExists('task_recurrences');
        Schema::table('tasks', fn (Blueprint $t) => $t->dropColumn('recurrence'));
    }
};

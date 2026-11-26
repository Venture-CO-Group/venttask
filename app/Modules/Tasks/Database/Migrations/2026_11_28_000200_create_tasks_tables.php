<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * spec 8.1 · 15.2: a task; no section_id here (project_tasks carries section and order).
         * root_id is the top ancestor (itself for a top-level task): visibility follows the root.
         * deleted_batch groups a task and the subtasks deleted with it, so restore brings back exactly those.
         */
        Schema::workspaceTable('tasks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('parent_id', 26)->nullable();
            $table->char('root_id', 26);
            $table->string('title', 500);
            $table->string('assignee_sub', 255)->nullable();
            $table->string('priority', 8)->default('none');
            $table->date('start_on')->nullable();
            // An all-day due date is a DATE (never shifts with a time zone); a timed one is UTC.
            $table->date('due_on')->nullable();
            $table->timestampTz('due_at')->nullable();
            $table->string('position', 255)->collation('C');
            $table->timestampTz('completed_at')->nullable();
            $table->string('completed_by', 255)->nullable();
            $table->string('created_by', 255);
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->char('deleted_batch', 26)->nullable()->index();
            $table->index('root_id');
            $table->index(['assignee_sub', 'due_on']);
        });
        // Live rows are what every view reads; the trash (deleted_at set) is the rare case.
        DB::statement('CREATE INDEX tasks_live_children ON tasks (parent_id, position) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX tasks_parent_any ON tasks (parent_id, position)');
        // A user's own top-level tasks (the private list's order).
        DB::statement('CREATE INDEX tasks_own_roots ON tasks (created_by, position) WHERE parent_id IS NULL');
        DB::statement('CREATE INDEX tasks_trash ON tasks (deleted_at) WHERE deleted_at IS NOT NULL');
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT tasks_parent FOREIGN KEY (parent_id) REFERENCES tasks (id) ON DELETE CASCADE');
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT tasks_root FOREIGN KEY (root_id) REFERENCES tasks (id) ON DELETE CASCADE DEFERRABLE INITIALLY DEFERRED');
        DB::statement("ALTER TABLE tasks ADD CONSTRAINT tasks_priority CHECK (priority IN ('none', 'low', 'medium', 'high', 'urgent'))");
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT tasks_due_one_kind CHECK (due_on IS NULL OR due_at IS NULL)');
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT tasks_not_own_parent CHECK (parent_id IS NULL OR parent_id <> id)');

        // A task in several projects, each with its own section and order (ADR-0004, spec 4).
        Schema::workspaceTable('project_tasks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignUlid('section_id')->nullable()->constrained('sections')->nullOnDelete();
            $table->string('position', 255)->collation('C');
            $table->timestampsTz();
            $table->unique(['project_id', 'task_id']);
            $table->index(['project_id', 'section_id', 'position']);
            $table->index('task_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_tasks');
        Schema::dropIfExists('tasks');
    }
};

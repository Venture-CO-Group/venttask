<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_runs', function (Blueprint $table): void {
            $table->jsonb('progress')->nullable();               // step, file, done, total (Figma 118:9344)
            $table->timestampTz('cancel_requested_at')->nullable();
            $table->string('log_key', 255)->nullable();          // the run's log (CSV) in the file storage
        });

        /*
         * A task whose Asana assignee was invited during the import (spec 11.2): it stays
         * unassigned and goes to them when they join (Figma 118:9633).
         */
        Schema::workspaceTable('import_pending_assignees', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('run_id')->constrained('import_runs')->cascadeOnDelete();
            $table->string('email', 320);
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['workspace_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_pending_assignees');
        Schema::table('import_runs', function (Blueprint $table): void {
            $table->dropColumn(['progress', 'cancel_requested_at', 'log_key']);
        });
    }
};

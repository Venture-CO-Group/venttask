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
        // spec 4: a label belongs to the workspace, has a colour, and a task may carry several.
        Schema::workspaceTable('labels', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name', 64);
            $table->string('color', 32);
            $table->string('created_by', 255);
            $table->timestampsTz();
            $table->softDeletesTz();
        });
        DB::statement('CREATE UNIQUE INDEX labels_name_unique ON labels (workspace_id, lower(name)) WHERE deleted_at IS NULL');

        Schema::workspaceTable('task_labels', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignUlid('label_id')->constrained('labels')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['task_id', 'label_id']);
            $table->index('label_id');
        });

        // spec 8.3: a project's own extra fields (at most 20), seven types.
        Schema::workspaceTable('custom_fields', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('type', 16); // text | number | select | multi_select | date | person | checkbox
            $table->string('position', 255);
            $table->boolean('show_on_cards')->default(false);
            $table->string('created_by', 255);
            $table->timestampsTz();
            $table->softDeletesTz();
            $table->index(['project_id', 'deleted_at']);
        });

        Schema::workspaceTable('custom_field_options', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('field_id')->constrained('custom_fields')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('color', 32);
            $table->string('position', 255);
            $table->timestampsTz();
            $table->softDeletesTz();
            $table->index('field_id');
        });

        /*
         * spec 8.3: values in typed columns — never a JSON blob — so they can be filtered and
         * sorted. One row per task and field; a multi-select has one row per chosen option.
         */
        Schema::workspaceTable('task_field_values', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignUlid('field_id')->constrained('custom_fields')->cascadeOnDelete();
            $table->text('value_text')->nullable();
            $table->decimal('value_number', 20, 6)->nullable();
            $table->date('value_date')->nullable();
            $table->boolean('value_bool')->nullable();
            $table->string('value_sub', 255)->nullable();
            $table->foreignUlid('option_id')->nullable()->constrained('custom_field_options')->cascadeOnDelete();
            $table->timestampsTz();
            $table->index(['field_id', 'value_number']);
            $table->index(['field_id', 'value_date']);
            $table->index(['field_id', 'option_id']);
        });
        DB::statement('CREATE UNIQUE INDEX task_field_values_one ON task_field_values (task_id, field_id, option_id) NULLS NOT DISTINCT');
    }

    public function down(): void
    {
        Schema::dropIfExists('task_field_values');
        Schema::dropIfExists('custom_field_options');
        Schema::dropIfExists('custom_fields');
        Schema::dropIfExists('task_labels');
        Schema::dropIfExists('labels');
    }
};

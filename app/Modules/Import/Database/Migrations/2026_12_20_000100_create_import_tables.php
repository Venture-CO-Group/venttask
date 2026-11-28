<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * spec 11.2 / ADR-0009: one import, from the uploaded file to its report. A draft stays
         * when the wizard is left (uiux 5.10); a finished run can be undone for 7 days.
         */
        Schema::workspaceTable('import_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('created_by', 255);
            $table->string('status', 16)->default('draft'); // draft | queued | running | done | failed | undone
            $table->string('source', 8)->default('file');      // file | api (M4.3)
            $table->jsonb('mapping')->nullable();               // people, fields, options (M4.2)
            $table->jsonb('options')->nullable();               // completed tasks, target, mute (M4.2)
            $table->jsonb('report')->nullable();                // what the run did (M4.2)
            $table->string('error_code', 64)->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('undo_until')->nullable();
            $table->timestampTz('undone_at')->nullable();
            $table->timestampsTz();
            $table->index(['workspace_id', 'created_at']);
        });

        // spec 11.2 step 1: several files in one import, one project each.
        Schema::workspaceTable('import_sources', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('run_id')->constrained('import_runs')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('status', 16)->default('uploading'); // uploading | ready | unreadable
            $table->string('file_name', 255);
            $table->string('file_key', 255);                    // in the file storage; removed with the run
            $table->unsignedBigInteger('file_bytes');
            $table->string('format', 16)->nullable();           // asana_csv | asana_json | generic_csv
            $table->jsonb('detection')->nullable();             // + the 20-row preview
            $table->jsonb('columns')->nullable();               // generic CSV: role → column
            $table->jsonb('counts')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->ulid('project_id')->nullable();             // the project it went into (M4.2)
            $table->timestampsTz();
            $table->index(['run_id', 'position']);
        });

        /*
         * Rule 8: every imported entity remembers where it came from; the same source again
         * updates it instead of creating a second one.
         */
        Schema::workspaceTable('external_refs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('source', 16);          // asana | csv
            $table->string('entity_type', 16);     // project | section | task | label | field | comment | file
            $table->string('external_id', 255);
            $table->ulid('entity_id');
            $table->foreignUlid('run_id')->nullable()->constrained('import_runs')->nullOnDelete(); // the run that created it
            $table->string('content_hash', 64)->nullable();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'source', 'entity_type', 'external_id']);
            $table->index(['entity_type', 'entity_id']);
        });

        // What one run created or changed, for its undo and its "changed since" warning.
        Schema::workspaceTable('import_items', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('run_id')->constrained('import_runs')->cascadeOnDelete();
            $table->string('entity_type', 16);
            $table->ulid('entity_id');
            $table->string('action', 8);           // created | updated
            $table->unsignedInteger('version')->nullable(); // the task's version right after the run
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['run_id', 'entity_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_items');
        Schema::dropIfExists('external_refs');
        Schema::dropIfExists('import_sources');
        Schema::dropIfExists('import_runs');
    }
};

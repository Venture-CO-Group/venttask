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
         * spec 9: a file on a task. The bytes live in FileStorage under {workspace}/{task}/{file} —
         * the original name only here. Two states: the upload (pending → complete) and the scan
         * (pending → clean | infected | unscanned). Deleted files wait 30 days in the trash.
         */
        Schema::workspaceTable('files', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('uploaded_by', 255);
            $table->string('name', 255);
            $table->string('mime', 127);
            $table->unsignedBigInteger('bytes');
            $table->string('storage_key', 255)->unique();
            $table->string('upload_status', 16)->default('pending');
            $table->string('scan_status', 16)->default('pending');
            $table->unsignedSmallInteger('scan_attempts')->default(0);
            $table->timestampTz('scanned_at')->nullable();
            $table->string('thumbnail_key', 255)->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->timestampsTz();
            $table->index(['task_id', 'created_at']);
            $table->index(['workspace_id', 'upload_status']);
            $table->index(['scan_status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('files');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // spec 11.6: a workspace archive, prepared in the background, downloadable for 7 days.
        Schema::workspaceTable('export_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('created_by', 255);
            $table->string('status', 16)->default('queued'); // queued | running | done | failed | expired
            $table->string('file_key', 255)->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->jsonb('counts')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();
            $table->index(['workspace_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('export_runs');
    }
};

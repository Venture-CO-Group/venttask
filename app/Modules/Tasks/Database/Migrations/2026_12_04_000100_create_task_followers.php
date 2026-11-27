<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** spec 8.1: followers hear about a task — its creator, assignee, commenters, the mentioned, and who chose to. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('task_followers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['task_id', 'sub']);
            $table->index('sub');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_followers');
    }
};

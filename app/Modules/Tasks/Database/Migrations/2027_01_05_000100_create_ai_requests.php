<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M6.9 (ADR-0016): one row per request to the AI assistant — WITHOUT content. Who asked, the model,
 * token counts, the names of the tools it called, how many changes the plan had, its state
 * (planned → applied → undone, or refused / failed), a hash of the plan (Apply must send back the
 * very plan it was shown, never anything else) and the Undo's token row. The monthly request quota
 * counts these rows. Tenant data: RLS like every workspace table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('ai_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('sub', 255);
            $table->string('status', 16);
            $table->string('model', 64)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->jsonb('tool_names')->default('[]');
            $table->unsignedSmallInteger('change_count')->default(0);
            $table->string('plan_hash', 64)->nullable();
            $table->ulid('undo_token_id')->nullable();
            $table->timestampTz('applied_at')->nullable();
            $table->timestampsTz();
            $table->index(['workspace_id', 'created_at']);
            $table->index(['sub', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_requests');
    }
};

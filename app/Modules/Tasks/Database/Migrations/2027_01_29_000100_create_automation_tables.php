<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7.8 (ADR-0022): project automations. Expand-only — two new tenant tables (RLS through
 * Schema::workspaceTable); deleting the project or the workspace removes both (cascade).
 *
 * - automation_rules: a project's rule — a versioned JSON triple (trigger, conditions ≤ 5, actions
 *   ≤ 5; schema_version). It runs as created_by (whoever last saved it) with that person's live rights;
 *   null once ventSSO erased them (the rule is paused then, never deleted). `enabled` is the admins'
 *   own switch; paused_reason / paused_at the automatic one (rate = loop protection, access = the
 *   creator lost the project, erased). Soft delete for the Undo; version for If-Match.
 * - automation_runs: one row per (rule, event) — the unique pair is the idempotency of a run. Content
 *   is never stored: ids, the outcome, an error code, the depth and the action types it applied.
 *   Kept 30 days (automations:prune).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('automation_rules', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 120);
            $table->boolean('enabled')->default(true);
            $table->string('created_by', 255)->nullable();
            $table->jsonb('trigger');
            $table->jsonb('conditions')->default('[]');
            $table->jsonb('actions');
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->string('paused_reason', 16)->nullable();
            $table->timestampTz('paused_at')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE automation_rules ADD CONSTRAINT automation_rules_paused_reason CHECK (paused_reason IS NULL OR paused_reason IN ('rate', 'access', 'erased'))");
        DB::statement('ALTER TABLE automation_rules ADD CONSTRAINT automation_rules_lists CHECK (jsonb_array_length(conditions) <= 5 AND jsonb_array_length(actions) BETWEEN 1 AND 5)');
        // The subscriber's look-up: a project's live rules.
        DB::statement('CREATE INDEX automation_rules_project ON automation_rules (project_id) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX automation_rules_created_by ON automation_rules (created_by) WHERE created_by IS NOT NULL');

        Schema::workspaceTable('automation_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('rule_id')->constrained('automation_rules')->cascadeOnDelete();
            // The outbox event's id, or due:{task}:{day} for the due-date trigger.
            $table->string('event_id', 64);
            $table->foreignUlid('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->string('status', 16)->default('queued');
            $table->string('error_code', 32)->nullable();
            $table->unsignedSmallInteger('depth')->default(1);
            $table->jsonb('actions')->nullable();
            // One bulk action's id: its runs count as one for the rule's rate (ADR-0022).
            $table->char('batch_id', 26)->nullable();
            $table->timestampTz('created_at');
            $table->timestampTz('finished_at')->nullable();
            $table->unique(['rule_id', 'event_id']);
            $table->index(['rule_id', 'created_at']);
        });
        DB::statement("ALTER TABLE automation_runs ADD CONSTRAINT automation_runs_status CHECK (status IN ('queued', 'success', 'skipped', 'conflict', 'failed', 'stopped'))");
        DB::statement('CREATE INDEX automation_runs_retention ON automation_runs (created_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_rules');
    }
};

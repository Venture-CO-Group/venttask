<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.5 T6 (spec 15.1, 23.5; Figma 143:22557, 143:22798). Expand-only.
 * project_templates: a project's or a task's snapshot, saved for the workspace (owners and admins
 * manage those) or for one person (owner_sub). The payload is a versioned JSON snapshot with dates
 * as day offsets — never assignees, comments, attachments or time. Workspace-scoped (RLS): a
 * template never carries data to another workspace (copying across is M7). A deleted one stays
 * (deleted_at) for its Undo. projects.template stays the built-in starter's key (onboarding).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('project_templates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('kind', 8);
            $table->string('scope', 16);
            $table->string('owner_sub', 255);
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->string('color', 32)->nullable();
            $table->unsignedSmallInteger('version');
            $table->jsonb('payload');
            $table->unsignedInteger('section_count')->default(0);
            $table->unsignedInteger('task_count')->default(0);
            $table->unsignedInteger('subtask_count')->default(0);
            $table->jsonb('preview');
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->timestampsTz();
            $table->index(['kind', 'scope', 'deleted_at']);
            $table->index(['owner_sub', 'kind']);
        });
        DB::statement("ALTER TABLE project_templates ADD CONSTRAINT project_templates_kind CHECK (kind IN ('project', 'task'))");
        DB::statement("ALTER TABLE project_templates ADD CONSTRAINT project_templates_scope CHECK (scope IN ('workspace', 'personal'))");
        DB::statement('ALTER TABLE project_templates ADD CONSTRAINT project_templates_payload_small CHECK (octet_length(payload::text) <= 5000000)');
        DB::statement('ALTER TABLE project_templates ADD CONSTRAINT project_templates_preview_small CHECK (octet_length(preview::text) <= 4096)');
    }

    public function down(): void
    {
        Schema::dropIfExists('project_templates');
    }
};

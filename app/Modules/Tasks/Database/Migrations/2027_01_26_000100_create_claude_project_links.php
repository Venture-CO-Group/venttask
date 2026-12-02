<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7.14 (Figma 167:26650; owner decision: link only): a Claude (Team) project linked to a ventTask
 * project or task — one new tenant table (RLS through workspaceTable), no change to any existing one.
 *
 * The subject is a project or a task, each as its own foreign key (exactly one is set), so a project or
 * task deleted for good takes its link along. One link per subject (partial unique indexes). The URL is
 * only ever https://claude.ai/project/<uuid> (the same rule as the Action, checked again here); the
 * label is plain text up to 120 characters. created_by is nulled when the account is erased
 * (ForgetErasedClaudeLinks); the link itself stays with the workspace.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('claude_project_links', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->nullable()->constrained('projects')->cascadeOnDelete();
            $table->foreignUlid('task_id')->nullable()->constrained('tasks')->cascadeOnDelete();
            $table->string('url', 64);
            $table->string('label', 120)->nullable();
            $table->string('created_by', 255)->nullable();
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE claude_project_links ADD CONSTRAINT claude_project_links_one_subject CHECK (num_nonnulls(project_id, task_id) = 1)');
        DB::statement("ALTER TABLE claude_project_links ADD CONSTRAINT claude_project_links_url CHECK (url ~ '^https://claude\\.ai/project/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\$')");
        DB::statement('CREATE UNIQUE INDEX claude_project_links_project ON claude_project_links (project_id) WHERE project_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX claude_project_links_task ON claude_project_links (task_id) WHERE task_id IS NOT NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('claude_project_links');
    }
};

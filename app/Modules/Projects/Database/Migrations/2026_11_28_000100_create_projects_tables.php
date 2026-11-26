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
        // spec 7.1 · 15.1: a project (= board) with visibility workspace | private (ADR-0003).
        Schema::workspaceTable('projects', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name', 120);
            $table->string('color', 32)->nullable();
            $table->string('icon', 32)->nullable();
            $table->string('visibility', 16)->default('workspace');
            $table->string('default_view', 16)->default('list');
            // The role a workspace member gets on joining a workspace-visible project (spec 5.2).
            $table->string('member_default_role', 16)->default('editor');
            $table->string('template', 32)->nullable();
            $table->string('created_by', 255);
            $table->unsignedInteger('version')->default(1);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
        });
        DB::statement('CREATE INDEX projects_trash ON projects (deleted_at) WHERE deleted_at IS NOT NULL');
        DB::statement("ALTER TABLE projects ADD CONSTRAINT projects_visibility CHECK (visibility IN ('workspace', 'private'))");
        DB::statement("ALTER TABLE projects ADD CONSTRAINT projects_default_view CHECK (default_view IN ('list', 'board', 'calendar'))");
        DB::statement("ALTER TABLE projects ADD CONSTRAINT projects_member_default_role CHECK (member_default_role IN ('editor', 'commenter', 'viewer'))");

        // Project roles live in ventTask (spec 5.2); workspace admins/owners are project admins everywhere.
        Schema::workspaceTable('project_members', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->string('role', 16);
            $table->timestampsTz();
            $table->unique(['project_id', 'sub']);
            $table->index(['sub', 'project_id']);
        });
        DB::statement("ALTER TABLE project_members ADD CONSTRAINT project_members_role CHECK (role IN ('admin', 'editor', 'commenter', 'viewer'))");

        // Sections (= board columns). Position: fractional index, compared byte-wise (ADR-0004).
        Schema::workspaceTable('sections', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('position', 255)->collation('C');
            $table->boolean('is_done_column')->default(false);
            $table->timestampsTz();
            $table->index(['project_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sections');
        Schema::dropIfExists('project_members');
        Schema::dropIfExists('projects');
    }
};

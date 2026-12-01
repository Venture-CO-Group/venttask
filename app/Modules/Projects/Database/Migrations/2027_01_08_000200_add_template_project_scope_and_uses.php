<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M6.10 (Figma 156:26037, 156:26299): a task template "Available in: This project" — a third scope
 * bound to one project (seen by whoever sees that project, rule 2) — and "used N×" in the manager.
 * Expand only: two nullable / defaulted columns; the scope CHECK widens (new constraint NOT VALID,
 * validated, then the old one goes — no row changes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_templates', function (Blueprint $table): void {
            $table->char('project_id', 26)->nullable();
            $table->unsignedInteger('use_count')->default(0);
            $table->index(['project_id', 'kind']);
        });
        DB::statement("ALTER TABLE project_templates ADD CONSTRAINT project_templates_scope_v2 CHECK (scope IN ('workspace', 'personal', 'project')) NOT VALID");
        DB::statement('ALTER TABLE project_templates VALIDATE CONSTRAINT project_templates_scope_v2');
        DB::statement('ALTER TABLE project_templates DROP CONSTRAINT IF EXISTS project_templates_scope');
        DB::statement("ALTER TABLE project_templates ADD CONSTRAINT project_templates_project_scope CHECK ((scope = 'project') = (project_id IS NOT NULL)) NOT VALID");
        DB::statement('ALTER TABLE project_templates VALIDATE CONSTRAINT project_templates_project_scope');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE project_templates DROP CONSTRAINT IF EXISTS project_templates_project_scope');
        DB::statement("ALTER TABLE project_templates ADD CONSTRAINT project_templates_scope CHECK (scope IN ('workspace', 'personal')) NOT VALID");
        DB::statement('ALTER TABLE project_templates DROP CONSTRAINT IF EXISTS project_templates_scope_v2');
        Schema::table('project_templates', fn (Blueprint $table) => $table->dropColumn(['project_id', 'use_count']));
    }
};

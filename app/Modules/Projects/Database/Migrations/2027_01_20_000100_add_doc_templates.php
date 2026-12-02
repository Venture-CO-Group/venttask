<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7.2 (b): a project doc saved as a template (kind 'doc': {title, body}, workspace or project
 * scope). Expand-only: the wider kind CHECK is added NOT VALID, validated next, and the narrower
 * one dropped in a migration of its own (the relaxing step).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE project_templates ADD CONSTRAINT project_templates_kind_v2 CHECK (kind IN ('project', 'task', 'doc')) NOT VALID");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE project_templates DROP CONSTRAINT IF EXISTS project_templates_kind_v2');
    }
};

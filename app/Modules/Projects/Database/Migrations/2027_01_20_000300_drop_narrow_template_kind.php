<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** M7.2 (b): the relaxing step on its own — the old kind CHECK (project, task) goes. No row changes. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE project_templates DROP CONSTRAINT IF EXISTS project_templates_kind');
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE project_templates ADD CONSTRAINT project_templates_kind CHECK (kind IN ('project', 'task')) NOT VALID");
    }
};

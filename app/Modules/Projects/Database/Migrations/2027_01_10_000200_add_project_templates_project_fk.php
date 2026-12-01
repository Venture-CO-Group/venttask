<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Closing review R8: a "This project" template goes with its project when the project is deleted for
 * good (the trash, or its 30 days) — a foreign key ON DELETE CASCADE. Added NOT VALID here (no scan
 * under the lock); validated in the next migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE project_templates ADD CONSTRAINT project_templates_project_id_foreign FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE NOT VALID');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE project_templates DROP CONSTRAINT IF EXISTS project_templates_project_id_foreign');
    }
};

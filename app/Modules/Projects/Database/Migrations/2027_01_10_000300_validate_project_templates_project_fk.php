<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * Closing review R8: validates the foreign key added NOT VALID before (a share lock only, rows keep
 * being written). Non-destructive: should a template point at a project that no longer exists (none
 * can in production — the column is new in M6.10), nothing is deleted; the key stays NOT VALID (it
 * still guards every new row and cascades) and the count is logged.
 */
return new class extends Migration
{
    public function up(): void
    {
        $orphans = (int) DB::selectOne('select count(*) as n from project_templates t where t.project_id is not null and not exists (select 1 from projects p where p.id = t.project_id)')->n;
        if ($orphans > 0) {
            Log::warning('project_templates_fk_not_validated', ['event' => 'migration', 'orphans' => $orphans]);

            return;
        }
        DB::statement('ALTER TABLE project_templates VALIDATE CONSTRAINT project_templates_project_id_foreign');
    }

    public function down(): void
    {
        // Nothing to undo: a validated key is the same key.
    }
};

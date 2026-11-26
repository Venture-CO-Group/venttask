<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Support\Rekey;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Position keys move to the integer-plus-fraction scheme (FractionalIndex): the old keys grew one
 * character every few appends and broke past 255. Every list is renumbered in its current order:
 * subtasks per parent, top-level tasks per creator, placements per project section, My Day per
 * person and day.
 */
return new class extends Migration
{
    public function up(): void
    {
        /** @var Connection $db */
        $db = DB::connection();
        Rekey::table($db, 'tasks', ['parent_id'], 'parent_id is not null');
        Rekey::table($db, 'tasks', ['created_by'], 'parent_id is null');
        Rekey::table($db, 'project_tasks', ['project_id', 'section_id']);
        Rekey::table($db, 'my_day_entries', ['sub', 'my_day_date']);
    }

    public function down(): void
    {
        // The new keys order the same way; nothing to undo.
    }
};

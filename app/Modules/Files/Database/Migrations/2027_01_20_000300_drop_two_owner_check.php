<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7.2 (c): the relaxing step on its own — the old CHECK num_nonnulls(task_id, post_id) = 1 goes,
 * so a doc's file (neither a task's nor a post's) can be written. files_one_owner_v2 (validated)
 * keeps "exactly one owner" for every row.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE files DROP CONSTRAINT IF EXISTS files_one_owner');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE files ADD CONSTRAINT files_one_owner CHECK (num_nonnulls(task_id, post_id) = 1) NOT VALID');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M6.10 (extra 1): the second half of NOT VALID → VALIDATE — checks the existing rows under a
 * SHARE UPDATE EXCLUSIVE lock (reads and writes go on), so the constraints hold for every row.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE files VALIDATE CONSTRAINT files_post_id_foreign');
        DB::statement('ALTER TABLE files VALIDATE CONSTRAINT files_one_owner');
    }

    public function down(): void
    {
        // Nothing to undo: a validated constraint is dropped by the previous migration's down().
    }
};

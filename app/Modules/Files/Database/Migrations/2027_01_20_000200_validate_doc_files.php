<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** M7.2 (c): NOT VALID → VALIDATE (SHARE UPDATE EXCLUSIVE: reads and writes go on). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE files VALIDATE CONSTRAINT files_doc_id_foreign');
        DB::statement('ALTER TABLE files VALIDATE CONSTRAINT files_one_owner_v2');
    }

    public function down(): void
    {
        // Nothing to undo: the previous migration's down() drops the constraints.
    }
};

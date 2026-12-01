<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M6.11 — H66 (1): the second half of NOT VALID → VALIDATE for file_pins_kind (reads and writes go
 * on while the existing rows — all 'note' by the default — are checked).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE file_pins VALIDATE CONSTRAINT file_pins_kind');
    }

    public function down(): void
    {
        // Nothing to undo: the constraint is dropped by the previous migration's down().
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** M7.2 (b): NOT VALID → VALIDATE. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE project_templates VALIDATE CONSTRAINT project_templates_kind_v2');
    }

    public function down(): void
    {
        // Nothing to undo: the previous migration's down() drops the constraint.
    }
};

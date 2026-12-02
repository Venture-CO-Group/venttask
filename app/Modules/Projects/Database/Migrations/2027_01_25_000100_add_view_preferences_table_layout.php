<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7.4 (Figma 167:26614, dev note 1): a person's Table layout — the visible columns in their order and
 * the widths — in its own column beside the 4 KB preferences (60 custom-field columns with widths do
 * not fit there). Expand-only: a nullable column (metadata-only) and its size check, added NOT VALID
 * and validated in a second step so the table is never locked for a scan under the ADD.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('view_preferences', function (Blueprint $table): void {
            $table->jsonb('table')->nullable();
        });
        DB::statement("ALTER TABLE view_preferences ADD CONSTRAINT view_preferences_table_small CHECK (\"table\" IS NULL OR (jsonb_typeof(\"table\") = 'object' AND octet_length(\"table\"::text) <= 8192)) NOT VALID");
        DB::statement('ALTER TABLE view_preferences VALIDATE CONSTRAINT view_preferences_table_small');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE view_preferences DROP CONSTRAINT IF EXISTS view_preferences_table_small');
        Schema::table('view_preferences', function (Blueprint $table): void {
            $table->dropColumn('table');
        });
    }
};

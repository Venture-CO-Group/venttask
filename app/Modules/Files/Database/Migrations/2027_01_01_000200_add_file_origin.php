<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.6 E3: a file that came in through a public form (origin 'form') is an outsider's upload —
 * nobody downloads it before ventSec says clean (rule 9: an unscanned one stays closed too).
 * Expand-only: a nullable column, existing rows unchanged (null = uploaded by a member).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('files', function (Blueprint $table): void {
            $table->string('origin', 16)->nullable();
        });
        DB::statement("ALTER TABLE files ADD CONSTRAINT files_origin CHECK (origin IS NULL OR origin IN ('form'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE files DROP CONSTRAINT IF EXISTS files_origin');
        Schema::table('files', fn (Blueprint $table) => $table->dropColumn('origin'));
    }
};

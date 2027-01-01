<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M8.1.2: whose token a run holds (only they choose from what it sees), and when a source's stored
 * file was removed — also one that was never recognised (GDPR). Expand-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_runs', fn (Blueprint $table) => $table->string('token_sub', 64)->nullable());
        Schema::table('import_sources', fn (Blueprint $table) => $table->timestampTz('pruned_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('import_sources', fn (Blueprint $table) => $table->dropColumn('pruned_at'));
        Schema::table('import_runs', fn (Blueprint $table) => $table->dropColumn('token_sub'));
    }
};

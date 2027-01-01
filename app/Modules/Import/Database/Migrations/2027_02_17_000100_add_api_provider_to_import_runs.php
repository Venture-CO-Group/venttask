<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** M8.1.2 (ADR-0028): whose token the run holds. Null: Asana, the only one before. Expand-only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_runs', fn (Blueprint $table) => $table->string('api_provider', 16)->nullable());
    }

    public function down(): void
    {
        Schema::table('import_runs', fn (Blueprint $table) => $table->dropColumn('api_provider'));
    }
};

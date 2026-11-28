<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_runs', function (Blueprint $table): void {
            // ADR-0010: sealed for this run only, set to null when it ends (success or failure).
            $table->text('token_sealed')->nullable();
            $table->string('asana_workspace', 64)->nullable();
        });
        Schema::table('import_sources', function (Blueprint $table): void {
            $table->string('external_id', 64)->nullable(); // the Asana project gid of an API source
        });
    }

    public function down(): void
    {
        Schema::table('import_sources', fn (Blueprint $table) => $table->dropColumn('external_id'));
        Schema::table('import_runs', fn (Blueprint $table) => $table->dropColumn(['token_sealed', 'asana_workspace']));
    }
};

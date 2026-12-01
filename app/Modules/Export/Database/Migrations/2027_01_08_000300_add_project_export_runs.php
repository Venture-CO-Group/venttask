<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * M6.10 extra 4 (Figma 156:26226, dev note 3 of 156:26360): a large project export is built in the
 * background like the workspace archive — one export_runs row with the project, the format and the
 * chosen options; it is downloadable for 24 h through a signed link given to its requester only.
 * Expand only: three nullable columns (a workspace archive keeps them null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_runs', function (Blueprint $table): void {
            $table->char('project_id', 26)->nullable();
            $table->string('format', 8)->nullable();
            $table->jsonb('options')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('export_runs', fn (Blueprint $table) => $table->dropColumn(['project_id', 'format', 'options']));
    }
};

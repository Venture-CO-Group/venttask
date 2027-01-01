<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // M8.1 (ADR-0028): the source had several people on the task — whoever joins is added beside the others.
        Schema::table('import_pending_assignees', function (Blueprint $table): void {
            $table->boolean('additional')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('import_pending_assignees', fn (Blueprint $table) => $table->dropColumn('additional'));
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The project the waiting task was imported into: a private one is opened to the person when they join.
        Schema::table('import_pending_assignees', function (Blueprint $table): void {
            $table->ulid('project_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('import_pending_assignees', fn (Blueprint $table) => $table->dropColumn('project_id'));
    }
};

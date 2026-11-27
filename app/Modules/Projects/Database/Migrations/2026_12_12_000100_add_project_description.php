<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // spec 4: a project has a short description (plain text, shown under its name).
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->string('description', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('description'));
    }
};

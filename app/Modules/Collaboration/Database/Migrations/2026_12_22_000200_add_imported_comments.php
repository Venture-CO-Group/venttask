<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // spec 11.3: an imported comment keeps its original author's name and says where it came from.
        Schema::table('comments', function (Blueprint $table): void {
            $table->string('imported_from', 16)->nullable();
            $table->string('imported_author', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('comments', fn (Blueprint $table) => $table->dropColumn(['imported_from', 'imported_author']));
    }
};

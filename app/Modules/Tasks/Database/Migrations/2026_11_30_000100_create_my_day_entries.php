<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * spec 6: "I do it today" — a task planned for a day in one person's My Day, without touching
         * its due date. Not done by midnight, it stays with a "from yesterday" mark (my_day_date in
         * the past). Personal order within the day: fractional position (ADR-0004).
         */
        Schema::workspaceTable('my_day_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->date('my_day_date');
            $table->string('position', 255)->collation('C');
            $table->timestampsTz();
            $table->unique(['task_id', 'sub']);
            $table->index(['sub', 'my_day_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('my_day_entries');
    }
};

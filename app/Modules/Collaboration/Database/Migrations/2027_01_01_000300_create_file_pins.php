<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.6 part B, E4 proofing (Figma 145:24140 + dev notes). Expand-only:
 * - file_pins: a numbered pin on a point of a clean image (x, y as a share of the width / height,
 *   0..1), resolvable, convertible into a subtask (subtask_id); soft-deleted for the Undo.
 * - comments.pin_id: the pin's thread is made of comments. The parent CHECK widens from "exactly
 *   one of task_id / post_id" to "exactly one of task_id / post_id / pin_id": the new constraint is
 *   added NOT VALID and validated (a read-only scan — every row has one of the first two), and only
 *   then is the narrower one dropped. No row changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('file_pins', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('file_id')->constrained('files')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->decimal('x', 7, 6);
            $table->decimal('y', 7, 6);
            $table->string('created_by', 255);
            $table->timestampTz('resolved_at')->nullable();
            $table->string('resolved_by', 255)->nullable();
            $table->ulid('subtask_id')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->timestampsTz();
            $table->unique(['file_id', 'number']);
        });
        Schema::table('file_pins', fn (Blueprint $table) => $table->foreign('subtask_id')->references('id')->on('tasks')->nullOnDelete());
        DB::statement('ALTER TABLE file_pins ADD CONSTRAINT file_pins_point CHECK (x >= 0 AND x <= 1 AND y >= 0 AND y <= 1)');

        Schema::table('comments', function (Blueprint $table): void {
            $table->foreignUlid('pin_id')->nullable()->constrained('file_pins')->cascadeOnDelete();
            $table->index(['pin_id', 'created_at']);
        });
        DB::statement('ALTER TABLE comments ADD CONSTRAINT comments_one_anchor CHECK (num_nonnulls(task_id, post_id, pin_id) = 1) NOT VALID');
        DB::statement('ALTER TABLE comments VALIDATE CONSTRAINT comments_one_anchor');
        DB::statement('ALTER TABLE comments DROP CONSTRAINT IF EXISTS comments_one_parent');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE comments DROP CONSTRAINT IF EXISTS comments_one_anchor');
        DB::statement('ALTER TABLE comments ADD CONSTRAINT comments_one_parent CHECK (num_nonnulls(task_id, post_id) = 1) NOT VALID');
        Schema::table('comments', fn (Blueprint $table) => $table->dropConstrainedForeignId('pin_id'));
        Schema::dropIfExists('file_pins');
    }
};

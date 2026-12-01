<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M6.10 (Figma 153:25790): who decided an approval, when, and the optional reason — shown on the
 * row after the decision ("You approved · Dec 1 14:02", "Rejected by Tamás · “…”"). Expand-only:
 * three nullable columns; rows written before stay as they are (no decision details shown).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->string('approval_decided_by', 255)->nullable();
            $table->timestampTz('approval_decided_at')->nullable();
            $table->string('approval_comment', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropColumn(['approval_decided_by', 'approval_decided_at', 'approval_comment']);
        });
    }
};

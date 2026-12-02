<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M7.10 security review (B2): the bytes a subject's log has taken since its last snapshot. Past the
 * cap the server starts a new epoch from the canonical JSON (it never needs to read Yjs for that),
 * so one editor cannot grow a log without bound. Expand-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crdt_subjects', function (Blueprint $table): void {
            $table->unsignedBigInteger('bytes_since_snapshot')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('crdt_subjects', fn (Blueprint $table) => $table->dropColumn('bytes_since_snapshot'));
    }
};

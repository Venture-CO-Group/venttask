<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ventPay v1.33.0 (HUMAN-QUEUE H6 step 5): how many seat changes ventPay has confirmed for the workspace.
 * It is the "sequence" of the seat sync's Idempotency-Key (workspace + target quantity + this number):
 * a retry of one change repeats the key, the next change — even back to an earlier quantity — gets a new
 * one. Expand-only: one nullable-free column with a default; nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions_mirror', function (Blueprint $table): void {
            $table->unsignedInteger('seats_changes')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions_mirror', function (Blueprint $table): void {
            $table->dropColumn('seats_changes');
        });
    }
};

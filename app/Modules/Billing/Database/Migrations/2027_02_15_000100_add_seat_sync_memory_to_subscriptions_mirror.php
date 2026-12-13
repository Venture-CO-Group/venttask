<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The seat sync's memory (ventPay v1.33.0), so a read-back does not re-queue what ventPay cannot take right now.
 * Expand-only, all nullable.
 * - seats_deferred_until: ventPay answered 409 (closed, paused, period not moved on); nothing is queued or sent before it.
 * - seats_refusal / seats_refusal_code: a permanent 4xx (quantity-not-applicable, quantity-above-price-tiers …) for one
 *   fingerprint of subscription + plan version + plan + target quantity; the same fingerprint is not sent again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions_mirror', function (Blueprint $table): void {
            $table->timestampTz('seats_deferred_until')->nullable();
            $table->string('seats_refusal', 64)->nullable();
            $table->string('seats_refusal_code', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions_mirror', function (Blueprint $table): void {
            $table->dropColumn(['seats_deferred_until', 'seats_refusal', 'seats_refusal_code']);
        });
    }
};

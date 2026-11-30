<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M6.7 E5 (spec 23.7): one browser's Web Push subscription — per account and device, the same in
 * every workspace (platform-level, keyed by sub, like notification_preferences). The endpoint and the
 * browser's keys are bearer-like secrets: stored APP_KEY-encrypted, found by the endpoint's SHA-256,
 * never logged. last_used_at is the device's cursor: what the service worker has already fetched.
 *
 * The digest (I4) now runs daily or weekly: digest_runs records which one (still one per local day).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_subscriptions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('sub', 255);
            $table->char('endpoint_hash', 64)->unique();
            $table->text('endpoint_encrypted');
            $table->text('keys_encrypted');
            $table->string('locale', 8)->default('en');
            $table->timestampTz('test_requested_at')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index('sub');
        });

        Schema::table('digest_runs', function (Blueprint $table): void {
            $table->string('frequency', 8)->default('daily');
        });
    }

    public function down(): void
    {
        Schema::table('digest_runs', function (Blueprint $table): void {
            $table->dropColumn('frequency');
        });
        Schema::dropIfExists('push_subscriptions');
    }
};

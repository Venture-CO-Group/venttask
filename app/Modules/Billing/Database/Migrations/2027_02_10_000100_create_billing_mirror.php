<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M5.1 (spec 16, ADR-0013): ventPay's answer about each workspace, kept here so ventTask works while
 * ventPay does not answer. Expand-only: three new tenant tables, nothing existing changes.
 * - subscriptions_mirror: one row per workspace — the snapshot's plan, status, access, validity and
 *   ETag, the subscription ventTask started (checkout), and when ventPay last answered (synced_at,
 *   the 72-hour grace counts from it) and was last asked (checked_at, the refresh throttle).
 * - entitlements: the snapshot's features, one row per key; value null = unlimited, 0 = not in the plan.
 * - usage_counters: per-workspace counters against the limits (filled by M5.2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('subscriptions_mirror', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('customer_ref', 64);
            $table->string('plan', 64)->nullable();
            $table->string('status', 32)->nullable();
            $table->string('access', 16)->nullable();
            $table->timestampTz('valid_until')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->string('etag', 255)->nullable();
            $table->uuid('subscription_id')->nullable();
            $table->uuid('plan_version_id')->nullable();
            $table->string('subscription_state', 32)->nullable();
            $table->unsignedInteger('seats_quantity')->nullable();
            $table->timestampTz('synced_at')->nullable();
            $table->timestampTz('checked_at')->nullable();
            $table->timestampsTz();
            $table->unique('workspace_id');
        });
        DB::statement("ALTER TABLE subscriptions_mirror ADD CONSTRAINT subscriptions_mirror_access CHECK (access IS NULL OR access IN ('full', 'read_only', 'revoked'))");

        Schema::workspaceTable('entitlements', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('key', 100);
            $table->bigInteger('value')->nullable();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'key']);
        });
        DB::statement('ALTER TABLE entitlements ADD CONSTRAINT entitlements_value CHECK (value IS NULL OR value >= 0)');

        Schema::workspaceTable('usage_counters', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('key', 100);
            $table->bigInteger('value')->default(0);
            $table->timestampsTz();
            $table->unique(['workspace_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_counters');
        Schema::dropIfExists('entitlements');
        Schema::dropIfExists('subscriptions_mirror');
    }
};

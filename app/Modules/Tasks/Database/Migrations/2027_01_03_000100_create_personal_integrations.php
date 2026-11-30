<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.8 I1 / I2 (spec 23.8): an account's own calendar feed and e-mail-to-task address —
 * platform-level, keyed by sub (one person, every workspace they belong to; like push_subscriptions).
 *
 * The secret in each URL / address is 32 random bytes (base64url) for the feed and 20 (base32) for the
 * address; stored as its SHA-256 (the lookup) and an APP_KEY-sealed copy (the settings show it again —
 * the M6.6 form-token decision). A regenerated or revoked one keeps its row for the 60-second Undo and
 * is pruned afterwards. Neither table carries a workspace_id: the address's target
 * (target_workspace_id / target_project_id) is the person's preference, checked against their
 * membership and the project's visibility on every e-mail, never trusted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_feeds', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('sub', 255);
            $table->char('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->jsonb('project_ids')->default('[]');
            $table->boolean('include_description')->default(false);
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('last_fetched_at')->nullable();
            $table->timestampsTz();
            $table->index('sub');
        });
        // One live feed per person (a regenerated one is revoked in the same transaction).
        DB::statement('CREATE UNIQUE INDEX calendar_feeds_one_live ON calendar_feeds (sub) WHERE revoked_at IS NULL');

        Schema::create('inbound_addresses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('sub', 255);
            $table->char('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->char('target_workspace_id', 26)->nullable();
            $table->char('target_project_id', 26)->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('last_received_at')->nullable();
            $table->timestampsTz();
            $table->index('sub');
        });
        DB::statement('CREATE UNIQUE INDEX inbound_addresses_one_live ON inbound_addresses (sub) WHERE revoked_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_addresses');
        Schema::dropIfExists('calendar_feeds');
    }
};

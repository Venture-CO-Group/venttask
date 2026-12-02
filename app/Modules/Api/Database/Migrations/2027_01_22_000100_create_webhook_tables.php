<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7.7 (ADR-0021): outgoing webhooks. Expand-only — two new tenant tables (RLS through
 * Schema::workspaceTable); deleting the workspace removes both (cascade, and the purge's sweep).
 *
 * - webhook_endpoints: an owner's / admin's HTTPS endpoint. The signing secret is sealed with the
 *   KEK (SecretSealer v2, aad venttask:webhook:{workspace}:{endpoint}); only its prefix is readable.
 *   During a rotation the previous secret lives until previous_until (24 h). created_by is the person
 *   whose live rights filter every payload (rule 2); null once ventSSO erased them (the endpoint is
 *   disabled then). `active` is the admins' own switch; disabled_at / disabled_reason the automatic
 *   one (3 days of failures, the creator lost the admin role, erasure). Soft delete for the Undo.
 * - webhook_deliveries: one row per (endpoint, event) — the unique pair keeps one event from being
 *   queued twice for an endpoint. The body is stored byte for byte (text, not jsonb: a retry sends
 *   the same bytes) for 7 days, then nulled (webhooks:prune). No response body is ever stored.
 *   built_for: whose rights built the body — it goes out only while that person owns the endpoint.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('webhook_endpoints', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('created_by', 255)->nullable();
            $table->string('url', 2048);
            $table->jsonb('events');
            $table->foreignUlid('project_id')->nullable()->constrained('projects')->cascadeOnDelete();
            $table->text('secret_sealed');
            $table->string('secret_prefix', 16);
            $table->text('previous_secret_sealed')->nullable();
            $table->timestampTz('previous_until')->nullable();
            $table->boolean('active')->default(true);
            $table->timestampTz('failing_since')->nullable();
            $table->timestampTz('disabled_at')->nullable();
            $table->string('disabled_reason', 32)->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE webhook_endpoints ADD CONSTRAINT webhook_endpoints_disabled_reason CHECK (disabled_reason IS NULL OR disabled_reason IN ('failing', 'creator_lost_access', 'creator_erased'))");
        DB::statement("ALTER TABLE webhook_endpoints ADD CONSTRAINT webhook_endpoints_https CHECK (url LIKE 'https://%')");

        Schema::workspaceTable('webhook_deliveries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('endpoint_id')->constrained('webhook_endpoints')->cascadeOnDelete();
            $table->char('event_id', 26);
            $table->string('event_type', 32);
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('last_attempt_at')->nullable();
            // Whose rights the body was built with (security review B1): sent only while that person still owns the endpoint.
            $table->string('built_for', 255)->nullable();
            // A worker holds the row while it sends (the lease is apart from the schedule: Retry now cannot cut in).
            $table->timestampTz('leased_until')->nullable();
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error_code', 32)->nullable();
            $table->text('payload')->nullable();
            $table->timestampsTz();
            $table->unique(['endpoint_id', 'event_id']);
            $table->index(['endpoint_id', 'id']);
        });
        DB::statement("ALTER TABLE webhook_deliveries ADD CONSTRAINT webhook_deliveries_status CHECK (status IN ('pending', 'retrying', 'succeeded', 'failed'))");
        DB::statement('ALTER TABLE webhook_deliveries ADD CONSTRAINT webhook_deliveries_attempts CHECK (attempts <= 8)');
        // The dispatcher's look-up: what is due now (only pending / retrying rows carry next_attempt_at).
        DB::statement('CREATE INDEX webhook_deliveries_due ON webhook_deliveries (next_attempt_at) WHERE next_attempt_at IS NOT NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_endpoints');
    }
};

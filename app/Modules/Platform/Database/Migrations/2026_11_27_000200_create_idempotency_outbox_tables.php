<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform tables (no workspace_id, on the RLS allowlist): keyed by account or by event.
 * Payloads stay server-side; nothing here is ever listed to a client.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('sub', 255);
            $table->string('key', 255);
            $table->string('method', 10);
            $table->string('path', 255);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('status')->nullable(); // null = still running
            $table->text('response_body')->nullable();
            $table->jsonb('response_headers')->nullable();
            $table->timestampTz('created_at');
            $table->timestampTz('expires_at')->index();
            $table->unique(['sub', 'key']);
        });

        Schema::create('outbox', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('event', 255);
            $table->jsonb('payload');
            $table->timestampTz('created_at');
            $table->timestampTz('available_at');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('dispatched_at')->nullable();
            $table->timestampTz('failed_at')->nullable(); // parked after the attempt limit
            $table->text('last_error')->nullable();
            $table->index(['dispatched_at', 'available_at']);
        });

        Schema::create('processed_events', function (Blueprint $table): void {
            $table->string('consumer', 120);
            $table->char('event_id', 26);
            $table->timestampTz('processed_at');
            $table->primary(['consumer', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_events');
        Schema::dropIfExists('outbox');
        Schema::dropIfExists('idempotency_keys');
    }
};

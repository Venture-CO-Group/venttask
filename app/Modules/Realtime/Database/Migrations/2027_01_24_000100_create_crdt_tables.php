<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7.10 (ADR-0024): the CRDT store — three new tenant tables (RLS through workspaceTable), no change
 * to any existing table. The server never reads a Yjs update; it orders, bounds and keeps them.
 * - crdt_subjects: one row per edited thing (a task's description, later a doc) — the row lock that
 *   hands out the monotonic seq, the current epoch, and the fingerprint of the canonical JSON the
 *   epoch is built on (a different one = it changed another way → a new epoch).
 * - crdt_updates: the append-only log (≤ 64 KB each, idempotent on client_update_id).
 * - crdt_snapshots: a client's compacted state (≤ 1 MB) up to a seq, per epoch.
 * Author columns are nulled when the account is erased (ForgetErasedCrdtAuthors).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('crdt_subjects', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('subject_type', 32);
            $table->ulid('subject_id');
            $table->unsignedInteger('epoch')->default(1);
            $table->unsignedBigInteger('last_seq')->default(0);
            $table->unsignedBigInteger('snapshot_seq')->default(0);
            $table->unsignedInteger('updates_since_snapshot')->default(0);
            $table->string('canonical_hash', 32)->nullable();
            $table->unsignedBigInteger('checkpoint_seq')->default(0);
            $table->timestampTz('checkpoint_at')->nullable();
            $table->string('checkpoint_by', 255)->nullable();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'subject_type', 'subject_id']);
        });

        Schema::workspaceTable('crdt_updates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('subject_type', 32);
            $table->ulid('subject_id');
            $table->unsignedInteger('epoch');
            $table->unsignedBigInteger('seq');
            $table->binary('update');
            $table->uuid('client_update_id');
            $table->string('author_sub', 255)->nullable();
            $table->timestampTz('created_at');
            $table->unique(['workspace_id', 'subject_type', 'subject_id', 'seq']);
            $table->unique(['workspace_id', 'subject_type', 'subject_id', 'client_update_id']);
        });

        Schema::workspaceTable('crdt_snapshots', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('subject_type', 32);
            $table->ulid('subject_id');
            $table->unsignedInteger('epoch');
            $table->unsignedBigInteger('upto_seq');
            $table->binary('state');
            $table->string('author_sub', 255)->nullable();
            $table->timestampTz('created_at');
            $table->unique(['workspace_id', 'subject_type', 'subject_id', 'epoch', 'upto_seq']);
        });

        foreach (['crdt_subjects', 'crdt_updates', 'crdt_snapshots'] as $table) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_subject_type CHECK (subject_type IN ('task_description', 'doc'))");
        }
        DB::statement('ALTER TABLE crdt_updates ADD CONSTRAINT crdt_updates_size CHECK (octet_length("update") BETWEEN 1 AND 65536)');
        DB::statement('ALTER TABLE crdt_snapshots ADD CONSTRAINT crdt_snapshots_size CHECK (octet_length(state) BETWEEN 1 AND 1048576)');
        DB::statement('ALTER TABLE crdt_updates ADD CONSTRAINT crdt_updates_seq CHECK (seq >= 1 AND epoch >= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('crdt_snapshots');
        Schema::dropIfExists('crdt_updates');
        Schema::dropIfExists('crdt_subjects');
    }
};

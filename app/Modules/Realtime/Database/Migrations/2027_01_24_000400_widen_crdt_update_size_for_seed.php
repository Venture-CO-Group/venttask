<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7.10 re-review (S4): the first update of an epoch — the seed, the whole canonical text — may be
 * as large as a snapshot (1 MB); CrdtLog keeps every other update at 64 KB. The CHECK only widens
 * (no row can violate it): added NOT VALID, validated, then the narrow one goes. Expand-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE crdt_updates ADD CONSTRAINT crdt_updates_size_seed CHECK (octet_length("update") BETWEEN 1 AND 1048576) NOT VALID');
        DB::statement('ALTER TABLE crdt_updates VALIDATE CONSTRAINT crdt_updates_size_seed');
        DB::statement('ALTER TABLE crdt_updates DROP CONSTRAINT IF EXISTS crdt_updates_size');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE crdt_updates ADD CONSTRAINT crdt_updates_size CHECK (octet_length("update") BETWEEN 1 AND 65536) NOT VALID');
        DB::statement('ALTER TABLE crdt_updates DROP CONSTRAINT IF EXISTS crdt_updates_size_seed');
    }
};

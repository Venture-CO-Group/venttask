<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7.10 (owner decision 2026-12-02, ADR-0024): the description gets its own version.
 * - tasks.description_version, NOT NULL DEFAULT 1 (a constant default: no table rewrite, no backfill).
 * - A shared-editing checkpoint bumps only description_version (CheckpointDescription), so typing
 *   never makes another field's If-Match PATCH stale; every other change of the description
 *   bumps it too — through this trigger, whatever the path (PATCH, import, erasure relabel, inbound
 *   mail…), unless the writer already moved it itself. Expand-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE tasks ADD COLUMN IF NOT EXISTS description_version integer NOT NULL DEFAULT 1');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION venttask_bump_description_version() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.description IS DISTINCT FROM OLD.description AND NEW.description_version = OLD.description_version THEN
                    NEW.description_version := OLD.description_version + 1;
                END IF;
                RETURN NEW;
            END;
            $$
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS tasks_description_version ON tasks');
        DB::statement('CREATE TRIGGER tasks_description_version BEFORE UPDATE OF description ON tasks FOR EACH ROW EXECUTE FUNCTION venttask_bump_description_version()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS tasks_description_version ON tasks');
        DB::statement('DROP FUNCTION IF EXISTS venttask_bump_description_version()');
        DB::statement('ALTER TABLE tasks DROP COLUMN IF EXISTS description_version');
    }
};

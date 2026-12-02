<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7.2 (c): a file can belong to a project doc (an image or an attachment on the page) — the same
 * table, storage, scan and download rules (rule 9), the same RLS policy (workspace_id). Expand-only:
 * doc_id is a new nullable column (metadata only, no rewrite); its foreign key and the wider
 * "exactly one owner" CHECK go in NOT VALID (no scan under the lock), validated next; the old
 * two-owner CHECK is dropped in a migration of its own; the index is built CONCURRENTLY in its own
 * migration (review). A short lock_timeout: the brief ACCESS EXCLUSIVE lock of ADD COLUMN gives up
 * instead of queueing every reader behind a long transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE files ADD COLUMN IF NOT EXISTS doc_id char(26) NULL');
        DB::statement('ALTER TABLE files ADD CONSTRAINT files_doc_id_foreign FOREIGN KEY (doc_id) REFERENCES project_docs (id) ON DELETE CASCADE NOT VALID');
        DB::statement('ALTER TABLE files ADD CONSTRAINT files_one_owner_v2 CHECK (num_nonnulls(task_id, post_id, doc_id) = 1) NOT VALID');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE files DROP CONSTRAINT IF EXISTS files_one_owner_v2');
        DB::statement('ALTER TABLE files DROP CONSTRAINT IF EXISTS files_doc_id_foreign');
        // The column stays: dropping it could lose doc files (no destructive down).
    }
};

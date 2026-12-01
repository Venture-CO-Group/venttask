<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M6.10 (extra 1, Figma 157:26224): a file can belong to a project post instead of a task — same
 * table, same storage, same scan and download rules (rule 9), same RLS policy (workspace_id).
 * Expand-only: task_id becomes nullable (metadata only), post_id is a new nullable column; the
 * "exactly one owner" CHECK is added NOT VALID here (no scan under the lock) and validated in the
 * next migration. Every existing row has a task_id, so it stays valid.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE files ALTER COLUMN task_id DROP NOT NULL');
        DB::statement('ALTER TABLE files ADD COLUMN IF NOT EXISTS post_id char(26) NULL');
        DB::statement('ALTER TABLE files ADD CONSTRAINT files_post_id_foreign FOREIGN KEY (post_id) REFERENCES project_posts (id) ON DELETE CASCADE NOT VALID');
        DB::statement('ALTER TABLE files ADD CONSTRAINT files_one_owner CHECK (num_nonnulls(task_id, post_id) = 1) NOT VALID');
        DB::statement('CREATE INDEX IF NOT EXISTS files_post_id_created_at_index ON files (post_id, created_at) WHERE post_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS files_post_id_created_at_index');
        DB::statement('ALTER TABLE files DROP CONSTRAINT IF EXISTS files_one_owner');
        DB::statement('ALTER TABLE files DROP CONSTRAINT IF EXISTS files_post_id_foreign');
        // The column and the nullable task_id stay: dropping them could lose post files (no destructive down).
    }
};

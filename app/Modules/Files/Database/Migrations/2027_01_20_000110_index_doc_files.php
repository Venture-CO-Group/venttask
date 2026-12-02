<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7.2 (c), review: the doc files' index built CONCURRENTLY, outside a transaction — reads and
 * writes on `files` go on while the table is read (a plain CREATE INDEX would block writes for that
 * long). IF NOT EXISTS: a box that already has it is left alone.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS files_doc_id_created_at_index ON files (doc_id, created_at) WHERE doc_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS files_doc_id_created_at_index');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M7.12 (ADR-0025): what an AI request was for — plan (M6.9), breakdown or summary. Expand only: a
 * column with a constant default (no rewrite; every existing row reads 'plan', which it was) and its
 * CHECK added NOT VALID (no table scan under lock), validated in the next migration. A short
 * lock_timeout: the brief lock of ADD COLUMN gives up instead of queueing behind a long reader. One
 * quota and one ledger for every purpose: the rows are counted together (AssistantUsage).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement("ALTER TABLE ai_requests ADD COLUMN IF NOT EXISTS purpose varchar(16) NOT NULL DEFAULT 'plan'");
        DB::statement("ALTER TABLE ai_requests ADD CONSTRAINT ai_requests_purpose CHECK (purpose IN ('plan', 'breakdown', 'summary')) NOT VALID");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ai_requests DROP CONSTRAINT IF EXISTS ai_requests_purpose');
        DB::statement('ALTER TABLE ai_requests DROP COLUMN IF EXISTS purpose');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M6.13 review S3: the nightly ventSSO reconcile is two-phase — the first "gone" answer only marks
 * the profile (reconcile_suspect_at); it is erased when a run at least 20 hours later still hears
 * "gone". reconcile_checked_at lets a run that hits its ceiling continue with the least recently
 * checked next night. Expand only: two nullable columns, nothing rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE user_profiles ADD COLUMN IF NOT EXISTS reconcile_suspect_at timestamptz NULL');
        DB::statement('ALTER TABLE user_profiles ADD COLUMN IF NOT EXISTS reconcile_checked_at timestamptz NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE user_profiles DROP COLUMN IF EXISTS reconcile_checked_at');
        DB::statement('ALTER TABLE user_profiles DROP COLUMN IF EXISTS reconcile_suspect_at');
    }
};

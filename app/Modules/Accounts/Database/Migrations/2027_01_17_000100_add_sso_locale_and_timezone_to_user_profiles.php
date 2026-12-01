<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M6.13 (H42, owner 2026-12-01): ventSSO owns the time zone and the language. These hold what
 * ventSSO last gave (its `zoneinfo` / `locale` claim); while set, they win over the local choice
 * and the settings show them as ventSSO's. Null: ventSSO gave none — the local value is the
 * person's own. Expand only: two nullable columns, nothing rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE user_profiles ADD COLUMN IF NOT EXISTS sso_locale varchar(5) NULL');
        DB::statement('ALTER TABLE user_profiles ADD COLUMN IF NOT EXISTS sso_timezone varchar(64) NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE user_profiles DROP COLUMN IF EXISTS sso_timezone');
        DB::statement('ALTER TABLE user_profiles DROP COLUMN IF EXISTS sso_locale');
    }
};

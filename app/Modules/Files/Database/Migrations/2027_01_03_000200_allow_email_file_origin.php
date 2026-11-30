<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M6.8 I2: an attachment that came in with an e-mail to a personal address (origin 'email') is an
 * outsider's file, like a form upload — nobody opens it before ventSec says clean (rule 9).
 * The CHECK only widens: every existing row stays valid.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE files DROP CONSTRAINT IF EXISTS files_origin');
        DB::statement("ALTER TABLE files ADD CONSTRAINT files_origin CHECK (origin IS NULL OR origin IN ('form', 'email'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE files DROP CONSTRAINT IF EXISTS files_origin');
        DB::statement("ALTER TABLE files ADD CONSTRAINT files_origin CHECK (origin IS NULL OR origin IN ('form'))");
    }
};

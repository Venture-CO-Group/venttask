<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The default privileges give the app role full DML; on the migrations ledger it only needs to read. */
return new class extends Migration
{
    public function up(): void
    {
        $app = DB::connection('pgsql')->getConfig('username');

        DB::statement("REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON migrations FROM \"{$app}\"");
        DB::statement("GRANT SELECT ON migrations TO \"{$app}\"");
    }

    public function down(): void
    {
        $app = DB::connection('pgsql')->getConfig('username');

        DB::statement("GRANT INSERT, UPDATE, DELETE ON migrations TO \"{$app}\"");
    }
};

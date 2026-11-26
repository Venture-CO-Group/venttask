<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Support\Rekey;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Position keys move to the integer-plus-fraction scheme (FractionalIndex): the old keys grew one
 * character every few appends and broke past 255. Every list is renumbered in its current order.
 */
return new class extends Migration
{
    public function up(): void
    {
        /** @var Connection $db */
        $db = DB::connection();
        Rekey::table($db, 'sections', ['project_id']);
    }

    public function down(): void
    {
        // The new keys order the same way; nothing to undo.
    }
};

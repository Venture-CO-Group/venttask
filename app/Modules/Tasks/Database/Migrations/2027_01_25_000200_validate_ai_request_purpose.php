<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/* M7.12: the purpose's CHECK, validated apart from the lock that added it. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE ai_requests VALIDATE CONSTRAINT ai_requests_purpose');
    }

    public function down(): void
    {
        // Nothing to undo: a validated constraint goes with the previous migration's down().
    }
};

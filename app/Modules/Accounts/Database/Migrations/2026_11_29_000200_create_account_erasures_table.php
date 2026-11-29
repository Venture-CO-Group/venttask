<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * spec 18 (H33, M5 security review B1): an erasure ventSSO asked for. The webhook (app role) writes
 * the request; accounts:erase-pending (owner role, scheduler) carries it out across workspaces. The
 * address is kept only until then — to find invitations and import hand-overs made out to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_erasures', function (Blueprint $table): void {
            $table->string('sub', 191)->primary();
            $table->string('email', 320)->nullable();
            $table->string('name', 255)->nullable();
            $table->timestampTz('requested_at');
            $table->timestampTz('done_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_erasures');
    }
};

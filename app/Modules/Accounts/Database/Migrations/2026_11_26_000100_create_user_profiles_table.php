<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform-level (not tenant) table: one row per ventSSO account, keyed by `sub`.
 * There is deliberately no users table and no password column — ventSSO owns identity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_profiles', function (Blueprint $table): void {
            $table->string('sub', 255)->primary();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('locale', 5)->default('en');
            $table->string('timezone', 64)->default('UTC');
            $table->unsignedSmallInteger('week_start')->default(1);
            $table->char('last_workspace_id', 26)->nullable();
            $table->jsonb('ui_prefs')->default('{}');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_profiles');
    }
};

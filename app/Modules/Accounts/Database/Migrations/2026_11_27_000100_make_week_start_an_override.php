<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** week_start is an override (spec 13.6): null = the language default (Sunday for en, Monday otherwise). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->unsignedSmallInteger('week_start')->nullable()->default(null)->change();
        });

        // Nobody could choose a week start before this release: the stored 1 was only the old
        // column default, so every account falls back to its language default.
        DB::table('user_profiles')->update(['week_start' => null]);
    }

    public function down(): void
    {
        DB::table('user_profiles')->whereNull('week_start')->update(['week_start' => 1]);

        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->unsignedSmallInteger('week_start')->nullable(false)->default(1)->change();
        });
    }
};

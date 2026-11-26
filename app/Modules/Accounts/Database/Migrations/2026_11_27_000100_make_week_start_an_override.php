<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** week_start is an override (spec 13.6): null = the language default (Sunday for en, Monday otherwise). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->unsignedSmallInteger('week_start')->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->unsignedSmallInteger('week_start')->nullable(false)->default(1)->change();
        });
    }
};

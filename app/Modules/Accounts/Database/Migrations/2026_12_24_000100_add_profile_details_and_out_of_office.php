<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.1 (spec 23): the profile mirror grows — display name, job title, department and photo are
 * ventSSO's (a mirror, not the truth); `bio` is ventTask's own (owner decision 2026-11-29).
 * `profile_version` guards the profile form (If-Match).
 *
 * `user_out_of_office` is platform-level like user_profiles: one row per account (`sub`), the same
 * in every workspace; dates are calendar days in the person's time zone (DATE).
 * Expand-only: every new column is nullable or defaulted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->string('display_name', 255)->nullable();
            $table->string('job_title', 255)->nullable();
            $table->string('department', 255)->nullable();
            $table->string('photo_url', 2048)->nullable();
            $table->string('bio', 500)->nullable();
            $table->unsignedInteger('profile_version')->default(1);
        });

        Schema::create('user_out_of_office', function (Blueprint $table): void {
            $table->string('sub', 255)->primary();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('message', 500)->nullable();
            $table->string('delegate_sub', 255)->nullable();
            $table->boolean('pause_digest')->default(true);
            $table->boolean('inbox_only')->default(true);
            $table->timestampsTz();
        });
        DB::statement('alter table user_out_of_office add constraint user_out_of_office_dates check (starts_on <= ends_on)');
    }

    public function down(): void
    {
        Schema::dropIfExists('user_out_of_office');
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->dropColumn(['display_name', 'job_title', 'department', 'photo_url', 'bio', 'profile_version']);
        });
    }
};

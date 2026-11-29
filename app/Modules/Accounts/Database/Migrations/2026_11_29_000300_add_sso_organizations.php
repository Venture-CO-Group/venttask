<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ventSSO v1.11 has no "organisations of a user" lookup: ventTask keeps the `organizations` claim
 * of the last sign-in (kept fresh by ventSSO's organization.member.* webhooks), and knows which
 * memberships are guests — ventSSO has owner / admin / member only; a ventTask guest is a member there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->jsonb('sso_organizations')->nullable();
            $table->timestampTz('sso_organizations_at')->nullable();
        });
        Schema::create('account_org_guests', function (Blueprint $table): void {
            $table->string('org_id', 64);
            $table->string('sub', 191);
            $table->timestampTz('created_at')->nullable();
            $table->primary(['org_id', 'sub']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_org_guests');
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->dropColumn(['sso_organizations', 'sso_organizations_at']);
        });
    }
};

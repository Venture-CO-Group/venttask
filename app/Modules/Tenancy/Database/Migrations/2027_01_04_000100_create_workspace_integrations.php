<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M6.8 G1 (and M6.9's AI switch): a workspace's own integration switches, set by its owners and
 * admins. One row per workspace and kind ("google_drive" now, "ai" with M6.9): on / off, the Google
 * Workspace domains whose accounts may pick files (empty = any account), and kind-specific settings.
 * No row = off. Tenant data: RLS like every workspace table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::workspaceTable('workspace_integrations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('kind', 32);
            $table->boolean('enabled')->default(false);
            $table->jsonb('allowed_domains')->default('[]');
            $table->jsonb('settings')->default('{}');
            $table->string('updated_by', 255)->nullable();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_integrations');
    }
};

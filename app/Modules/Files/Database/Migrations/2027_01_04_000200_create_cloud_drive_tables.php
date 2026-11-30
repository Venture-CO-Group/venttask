<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6.8 G1 (spec 23.8): Google Drive links on tasks.
 *
 * oauth_connections — platform-level, keyed by sub: a person's own Google account, used in every
 * workspace they belong to (the token is theirs, not the workspace's — like calendar_feeds). The
 * refresh token only sealed (envelope encryption under VENTTASK_TOKEN_KEK, crypto-core; the row id
 * and sub are its associated data). account_email / account_domain are what Google said in the
 * ID token (shown on the card; the domain is checked against each workspace's allowlist on every use).
 * A disconnected row keeps revoked_at for the 60-second Undo, then the token is revoked at Google and
 * the row deleted. One live connection per person and provider.
 *
 * drive_links — tenant data (RLS): a Drive file or folder linked to a task. Only what Google's API said
 * about the picked item (never what the browser claimed): id, type, name, mimeType, the icon URL
 * (allowlisted host) and the webViewLink (drive.google.com / docs.google.com). Content is never copied.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_connections', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('sub', 255);
            $table->string('provider', 16);
            $table->string('account_email', 320)->nullable();
            $table->string('account_domain', 255)->nullable();
            $table->string('scopes', 1024);
            $table->text('refresh_token_sealed');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampsTz();
            $table->index('sub');
        });
        DB::statement('CREATE UNIQUE INDEX oauth_connections_one_live ON oauth_connections (sub, provider) WHERE revoked_at IS NULL');

        Schema::workspaceTable('drive_links', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('provider', 16);
            $table->string('drive_id', 128);
            $table->string('kind', 8);
            $table->string('name', 255);
            $table->string('mime', 255);
            $table->string('icon', 512)->nullable();
            $table->string('web_view_link', 2048);
            $table->string('linked_by', 255);
            $table->timestampTz('deleted_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->timestampsTz();
            $table->index(['task_id', 'created_at']);
        });
        DB::statement("ALTER TABLE drive_links ADD CONSTRAINT drive_links_kind CHECK (kind IN ('file', 'folder'))");
        DB::statement('CREATE UNIQUE INDEX drive_links_one_live ON drive_links (task_id, provider, drive_id) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('drive_links');
        Schema::dropIfExists('oauth_connections');
    }
};

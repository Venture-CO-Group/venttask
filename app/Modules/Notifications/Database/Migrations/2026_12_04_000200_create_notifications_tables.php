<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * spec 10: one line of someone's Inbox. dedupe_key = notify:{event}:{user}:{kind} — a worker that
         * runs an event twice writes it once. read / archived ("done") / snoozed ("later") are the
         * recipient's own marks.
         */
        Schema::workspaceTable('notifications', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('sub', 255);
            $table->string('kind', 32);
            $table->foreignUlid('task_id')->nullable()->constrained('tasks')->cascadeOnDelete();
            $table->string('actor_sub', 255)->nullable();
            $table->jsonb('data')->nullable();
            $table->string('dedupe_key', 255)->unique();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampTz('snoozed_until')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['sub', 'archived_at', 'created_at']);
        });

        // E-mail deliveries waiting for ventMail (M2.4). Comments wait 15 minutes to be sent together.
        Schema::workspaceTable('notification_deliveries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('notification_id')->constrained('notifications')->cascadeOnDelete();
            $table->string('sub', 255);
            $table->string('channel', 16);
            $table->string('status', 16)->default('pending');
            $table->string('dedupe_key', 255)->unique();
            $table->timestampTz('available_at');
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['status', 'available_at']);
        });

        // "Mute this project" (spec 10): nothing from it reaches the person.
        Schema::workspaceTable('notification_mutes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('sub', 255);
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['sub', 'project_id']);
        });

        // Per account, not per workspace (Figma 117:8741 "My defaults"): which events, which channels.
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->string('sub', 255)->primary();
            $table->jsonb('settings');
            $table->timestampTz('updated_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('notification_mutes');
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('notifications');
    }
};

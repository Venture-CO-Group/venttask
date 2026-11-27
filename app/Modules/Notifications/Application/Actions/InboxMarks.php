<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Notifications\Application\Queries\NotificationSettings;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Queries\UserClock;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * What a person does with their own Inbox (spec 10): read, done (archive), later (until tomorrow
 * morning in their time zone), all read; their settings; muting a project. Only ever their own rows.
 */
final class InboxMarks
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly UserClock $clock,
        private readonly ProjectAccess $projects,
    ) {}

    /** @param  'read'|'unread'|'done'|'undone'|'later'  $mark */
    public function mark(string $sub, string $id, string $mark): void
    {
        $changes = match ($mark) {
            'read' => ['read_at' => now()],
            'unread' => ['read_at' => null],
            'done' => ['archived_at' => now(), 'read_at' => now()],
            'undone' => ['archived_at' => null],
            'later' => ['snoozed_until' => $this->clock->today($sub)->modify('+1 day 08:00')->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM)],
        };
        if ($this->db->table('notifications')->where('id', $id)->where('sub', $sub)->update($changes) === 0) {
            throw new ResourceNotFound;
        }
    }

    public function readAll(string $sub, ?string $workspaceId): int
    {
        return $this->db->table('notifications')->where('sub', $sub)->whereNull('read_at')
            ->when($workspaceId !== null, fn ($q) => $q->where('workspace_id', $workspaceId))->update(['read_at' => now()]);
    }

    /** @param  array<string, mixed>  $settings  validated */
    public function saveSettings(string $sub, array $settings): void
    {
        $this->db->statement(
            'insert into notification_preferences (sub, settings, updated_at) values (?, ?, now())
             on conflict (sub) do update set settings = excluded.settings, updated_at = now()',
            [$sub, json_encode(NotificationSettings::merge(NotificationSettings::defaults(), $settings), JSON_THROW_ON_ERROR)],
        );
    }

    public function muted(WorkspaceContext $context, string $projectId): bool
    {
        if ($this->projects->roleFor($context, $projectId) === null) {
            throw new ResourceNotFound;
        }

        return $this->db->table('notification_mutes')->where('sub', $context->sub)->where('project_id', $projectId)->exists();
    }

    public function mute(WorkspaceContext $context, string $projectId, bool $on): void
    {
        if ($this->projects->roleFor($context, $projectId) === null) {
            throw new ResourceNotFound;
        }
        if ($on) {
            $this->db->statement(
                'insert into notification_mutes (id, workspace_id, sub, project_id, created_at) values (?, ?, ?, ?, now()) on conflict (sub, project_id) do nothing',
                [(string) Str::ulid(), $context->workspaceId, $context->sub, $projectId],
            );
        } else {
            $this->db->table('notification_mutes')->where('sub', $context->sub)->where('project_id', $projectId)->delete();
        }
    }
}

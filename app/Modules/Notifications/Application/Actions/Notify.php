<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Notifications\Application\Queries\NotificationSettings;
use App\Modules\Notifications\Domain\Events\InboxChanged;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Writes Inbox lines (spec 10) — call inside the workspace's scope and a transaction. Never to
 * someone who left or cannot see the task; once per event, person and kind
 * (notify:{event}:{user}:{kind}). Browser push (M6.7): a delivery row that SendPushes sends.
 * E-mail: a delivery row that SendNotificationEmails sends through ventMail (kept — closing review I4,
 * owner decision 2026-12-01: it stays). M6.10 (Figma 160:26327): the Inbox always has the line; a muted project
 * reaches the Inbox only (no e-mail, no push);
 * the one who acted is told only if they asked for it ("Notify me about my own actions", off by default).
 */
final class Notify
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly NotificationSettings $settings,
        private readonly MembershipRole $members,
        private readonly TaskAccess $tasks,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  list<string>  $recipients
     * @param  list<string>  $projectIds  the task's projects (for mutes)
     * @param  array<string, mixed>  $data  what the line shows (an excerpt, a date)
     * @return list<string> who got a line
     */
    public function people(string $eventId, string $workspaceId, string $kind, ?string $taskId, ?string $actor, array $recipients, array $projectIds = [], array $data = [], bool $email = true): array
    {
        $done = [];
        foreach (array_unique($recipients) as $sub) {
            if ($sub === '' || str_starts_with($sub, 'system:')) {
                continue;
            }
            if ($sub === $actor && ! $this->settings->of($sub)['more']['own_actions']) {
                continue; // not about one's own action, unless asked for (M6.10 extra 6)
            }
            $role = $this->members->of($sub, $workspaceId);
            if ($role === null) {
                continue; // left the workspace
            }
            if ($taskId !== null && $this->tasks->roleForId(WorkspaceContext::scoped($sub, $workspaceId, $role), $taskId) === null) {
                continue; // cannot see it (a private task or project): not even its title
            }
            // A muted project reaches the Inbox only (Figma 160:26609).
            $muted = $projectIds !== [] && $this->db->table('notification_mutes')->where('sub', $sub)->whereIn('project_id', $projectIds)->exists();
            $wants = $this->settings->forKind($sub, $kind);
            $wants['email'] = $wants['email'] && $email && ! $muted; // an event that sends its own letter (the import report) is Inbox-only
            // M6.7 E5: a browser push only for someone with a browser that takes one (SendPushes sends it).
            $wants['push'] = ($wants['push'] ?? false) && $email && ! $muted && $this->db->table('push_subscriptions')->where('sub', $sub)->exists();
            if (! $wants['app'] && ! $wants['email'] && ! $wants['push']) {
                continue;
            }
            $id = (string) Str::ulid();
            $line = $muted ? [...$data, 'muted' => true] : $data; // the summary leaves it out
            $inserted = $this->db->affectingStatement(
                'insert into notifications (id, workspace_id, sub, kind, task_id, actor_sub, data, dedupe_key, read_at, archived_at, created_at)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, now()) on conflict (dedupe_key) do nothing',
                // E-mail only: the line exists (the e-mail points at it) but never shows in the Inbox.
                [$id, $workspaceId, $sub, $kind, $taskId, $actor, json_encode($line, JSON_THROW_ON_ERROR), "notify:{$eventId}:{$sub}:{$kind}", $wants['app'] ? null : now(), $wants['app'] ? null : now()],
            );
            if ($inserted === 0) {
                continue; // this event was already told to this person
            }
            if ($wants['email']) {
                // Comments on a followed task go out together after 15 minutes (spec 10).
                // One per line (kind): one event may tell one person two things (assigned + due changed).
                $this->db->table('notification_deliveries')->insertOrIgnore([
                    'id' => (string) Str::ulid(), 'workspace_id' => $workspaceId, 'notification_id' => $id, 'sub' => $sub, 'channel' => 'email',
                    'dedupe_key' => "notify:{$eventId}:{$sub}:{$kind}:email", 'available_at' => $kind === 'commented' ? now()->addMinutes(15) : now(), 'created_at' => now(),
                ]);
            }
            if ($wants['push']) {
                $this->db->table('notification_deliveries')->insertOrIgnore([
                    'id' => (string) Str::ulid(), 'workspace_id' => $workspaceId, 'notification_id' => $id, 'sub' => $sub, 'channel' => 'push',
                    'dedupe_key' => "notify:{$eventId}:{$sub}:{$kind}:push", 'available_at' => now(), 'created_at' => now(),
                ]);
            }
            if ($wants['app']) {
                $done[] = $sub;
            }
        }
        if ($done !== []) {
            $this->outbox->record(new InboxChanged($workspaceId, $done));
        }

        return $done;
    }
}

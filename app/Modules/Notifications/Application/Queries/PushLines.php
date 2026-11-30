<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Queries;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Notifications\Domain\ProjectLine;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Tasks\Application\Queries\MyDay;
use App\Modules\Tasks\Application\Queries\TaskFacts;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.7 E5 (Figma 146:25502 dev note 1): what a woken service worker shows. Never a task's title or a
 * comment — only the kind of event in the reader's language, the project's name when it is a
 * workspace-visible project the reader sees (a private project, a private task or a task without a
 * project: no name, the lock screen says only "New mention"), and a link. Read in the personal
 * scope; every line is checked again (it may have turned private since it was sent).
 *
 * Each browser keeps its own cursor (last_used_at): a line is shown once per browser; a new browser
 * starts at its subscription.
 */
final class PushLines
{
    /** More than this at once: one summary line ("5 new notifications") instead. */
    public const MAX = 3;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AccountSettings $accounts,
        private readonly Messages $messages,
        private readonly MyWorkspaces $workspaces,
        private readonly MyDay $tasks,
        private readonly TaskFacts $facts,
        private readonly ProjectAccess $access,
        private readonly ProjectNames $names,
        private readonly WorkspaceScope $scope,
    ) {}

    /** @return list<array{title: string, body: string, url: string, tag: string}>|null null: not one of this person's browsers */
    public function forDevice(string $sub, string $endpointHash, DateTimeImmutable $now): ?array
    {
        $device = $this->db->table('push_subscriptions')->where('sub', $sub)->where('endpoint_hash', $endpointHash)->first(['id', 'last_used_at', 'test_requested_at', 'created_at']);
        if ($device === null) {
            return null;
        }
        $since = (string) ($device->last_used_at ?? $device->created_at);
        $this->db->table('push_subscriptions')->where('id', $device->id)->update(['last_used_at' => $now->format(DATE_ATOM), 'test_requested_at' => null]);

        $locale = $this->accounts->locale($sub);
        $memberships = $this->workspaces->handle($sub);
        $byId = array_column($memberships, null, 'id');
        $hint = $this->messages->format($locale, 'notify.push.hint');
        $lines = [];
        if ($device->test_requested_at !== null) {
            $slug = (string) ($memberships[0]['slug'] ?? '');
            $lines[] = ['title' => $this->messages->format($locale, 'notify.push.test'), 'body' => $hint, 'url' => $slug === '' ? '/app' : "/w/{$slug}/settings/notifications", 'tag' => 'vt-test'];
        }

        $rows = $this->db->table('notification_deliveries as d')->join('notifications as n', 'n.id', '=', 'd.notification_id')
            ->where('d.sub', $sub)->where('d.channel', 'push')->where('d.status', 'sent')->where('d.sent_at', $device->last_used_at === null ? '>=' : '>', $since)
            ->orderBy('d.sent_at')->orderBy('d.id')->limit(100)
            ->get(['d.id', 'd.workspace_id', 'n.kind', 'n.task_id', 'n.data']);
        $taskIds = $rows->pluck('task_id')->filter()->map(fn ($id): string => (string) $id)->unique()->values()->all();
        $visibleTasks = $taskIds === [] ? [] : $this->tasks->visibleWorkspaces($sub, $memberships, $taskIds);

        $wanted = [];
        foreach ($rows as $row) {
            $ws = $byId[(string) $row->workspace_id] ?? null;
            if ($ws === null || ($row->task_id !== null && ! isset($visibleTasks[(string) $row->task_id]))) {
                continue;
            }
            $wanted[(string) $row->workspace_id][] = $row;
        }
        foreach ($wanted as $workspaceId => $group) {
            $ws = $byId[$workspaceId];
            $this->scope->run(WorkspaceContext::scoped($sub, $workspaceId, $ws['role']), function () use ($group, $ws, $locale, $hint, &$lines): void {
                $context = app(WorkspaceContext::class);
                foreach ($group as $row) {
                    $data = json_decode((string) $row->data, true) ?: [];
                    $line = $this->line($context, (string) $ws['slug'], $row, $data);
                    if ($line === null) {
                        continue; // a project line about a project I no longer see
                    }
                    [$name, $url] = $line;
                    $event = NotificationSettings::KIND_GROUP[(string) $row->kind] ?? 'followed';
                    $lines[] = [
                        'title' => $this->messages->format($locale, "notify.push.line.{$event}", ['named' => $name === null ? 'no' : 'yes', 'project' => $name ?? '']),
                        'body' => $hint,
                        'url' => $url ?? ($row->task_id !== null ? "/w/{$ws['slug']}?task={$row->task_id}" : "/w/{$ws['slug']}/inbox"),
                        'tag' => 'vt-'.$row->id,
                    ];
                }
            });
        }
        if (count($lines) > self::MAX) {
            $slug = (string) ($memberships[0]['slug'] ?? '');

            return [['title' => $this->messages->format($locale, 'notify.push.more', ['count' => count($lines)]), 'body' => $hint, 'url' => $slug === '' ? '/app' : "/w/{$slug}/inbox", 'tag' => 'vt-more']];
        }

        return $lines;
    }

    /**
     * The project name a line may show (or null) and, for a project line, where it opens.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string|null, 1: string|null}|null
     */
    private function line(WorkspaceContext $context, string $slug, object $row, array $data): ?array
    {
        if (ProjectLine::is((string) $row->kind)) {
            $projectId = is_string($data['project_id'] ?? null) ? $data['project_id'] : null;
            if ($projectId === null || $this->access->roleFor($context, $projectId) === null) {
                return null;
            }

            return [$this->names->shareable([$projectId])[$projectId] ?? null, ProjectLine::path((string) $row->kind, $slug, $projectId, $data)];
        }
        if ($row->task_id === null) {
            return [null, null];
        }
        $facts = $this->facts->of((string) $row->task_id);
        $visible = array_keys($this->access->rolesFor($context, $facts['project_ids'] ?? []));
        $named = $this->names->shareable(array_map('strval', $visible));
        foreach ($facts['project_ids'] ?? [] as $id) {
            if (isset($named[$id])) {
                return [$named[$id], null];
            }
        }

        return [null, null];
    }
}

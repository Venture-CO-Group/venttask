<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Export\Application\Queries\ExportLinks;
use App\Modules\Notifications\Domain\ProjectLine;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Tasks\Application\Queries\MyDay;
use App\Modules\Tasks\Application\Queries\TaskFacts;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * One person's Inbox across every workspace they belong to (spec 10, Figma 112:2959). Read in the
 * personal scope; a line about a task they can no longer see is left out (not even its title).
 */
final class Inbox
{
    public const FILTERS = ['all', 'mentions', 'assigned', 'comments', 'due', 'archived'];

    public const KINDS = [
        'mentions' => ['mentioned', 'post_mentioned', 'doc_mentioned'], 'comments' => ['commented', 'mentioned', 'post_reply', 'post_mentioned'],
        'due' => ['due_today', 'due_tomorrow', 'overdue', 'due_changed', 'reminder'],
        'assigned' => ['assigned', 'approval_approved', 'approval_changes_requested', 'approval_rejected'],
    ];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly MyDay $tasks,
        private readonly TaskFacts $facts,
        private readonly ProfileNames $names,
        private readonly MyWorkspaces $workspaces,
        private readonly ProjectAccess $access,
        private readonly ProjectNames $projectNames,
        private readonly WorkspaceScope $scope,
        private readonly ExportLinks $exportLinks,
    ) {}

    /**
     * @param  list<array{id: string, slug: string, name: string, role: string}>  $memberships
     * @return array{items: list<array<string, mixed>>, unread: int, next_cursor: string|null}
     */
    public function handle(string $sub, array $memberships, ?string $workspaceId, string $filter, ?string $cursor = null, int $perPage = 50): array
    {
        $query = $this->db->table('notifications')->where('sub', $sub)
            ->when($workspaceId !== null, fn ($q) => $q->where('workspace_id', $workspaceId))
            ->when($filter === 'archived', fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at')
                ->where(fn ($s) => $s->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now())))
            ->when(isset(self::KINDS[$filter]), fn ($q) => $q->whereIn('kind', self::KINDS[$filter]));
        if ($cursor !== null && preg_match('/^(.+)\|([0-9A-HJKMNP-TV-Z]{26})$/', (string) base64_decode($cursor, true), $m) === 1) {
            $query->whereRaw('(created_at, id) < (?, ?)', [$m[1], $m[2]]);
        }
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($perPage + 1)->get();
        $next = $rows->count() > $perPage ? $rows->slice($perPage - 1, 1)->first() : null;
        $rows = $rows->take($perPage);

        $taskIds = $rows->pluck('task_id')->filter()->map(fn ($id): string => (string) $id)->unique()->values()->all();
        $visible = $this->tasks->visibleWorkspaces($sub, $memberships, $taskIds);
        $titles = $this->facts->titles(array_keys($visible));
        // M7.2a: "with Bence and 2 others" names one of the other assignees of an assignment line.
        $withSubs = $rows->map(fn (object $n): mixed => (json_decode((string) $n->data, true) ?: [])['with_sub'] ?? null)->filter(fn ($s) => is_string($s))->all();
        $people = $this->names->of($rows->pluck('actor_sub')->merge($withSubs)->filter(fn ($s) => is_string($s) && ! str_starts_with($s, 'system:'))->map(fn ($s): string => (string) $s)->unique()->values()->all());
        $byId = array_column($memberships, null, 'id');
        $projects = $this->projectsOf($sub, $rows->all(), $byId);

        $items = [];
        foreach ($rows as $n) {
            if ($n->task_id !== null && ! isset($visible[(string) $n->task_id])) {
                continue;
            }
            $data = json_decode((string) $n->data, true) ?: [];
            // M6.3 N6, M6.6 E1: a line about a project — only while I may still see it (rule 2).
            $project = is_string($data['project_id'] ?? null) ? ($projects[$data['project_id']] ?? null) : null;
            if (ProjectLine::is((string) $n->kind) && $project === null) {
                continue;
            }
            $ws = $byId[(string) $n->workspace_id] ?? null;
            $items[] = [
                'id' => (string) $n->id,
                'kind' => (string) $n->kind,
                'workspace' => $ws === null ? null : ['id' => $ws['id'], 'slug' => $ws['slug'], 'name' => $ws['name']],
                'task' => $n->task_id === null ? null : $this->taskOf((string) $n->task_id, $titles, $data),
                'actor' => is_string($n->actor_sub) && ! str_starts_with($n->actor_sub, 'system:') ? ['sub' => $n->actor_sub, 'name' => $people[$n->actor_sub] ?? ''] : null,
                // A line not about a task opens its own page: the import's report, the export list.
                'link' => $ws === null ? null : match ((string) $n->kind) {
                    'import_finished', 'import_failed' => is_string($data['run_id'] ?? null) ? "/w/{$ws['slug']}/import/{$data['run_id']}" : null,
                    'export_ready', 'export_failed' => "/w/{$ws['slug']}/settings/import-export",
                    // M7.7: a switched-off webhook opens Settings · Webhooks.
                    'webhook_failing', 'webhook_orphaned' => "/w/{$ws['slug']}/settings/webhooks",
                    // M6.10 extra 4: the file itself, by a signed link that dies with it (24 h); the failure opens the project.
                    'project_export_ready' => $project !== null && is_string($data['export_id'] ?? null) && is_string($data['expires_at'] ?? null) && strtotime($data['expires_at']) > now()->getTimestamp()
                        ? $this->exportLinks->signed($ws['slug'], $data['export_id'], new \DateTimeImmutable($data['expires_at'])) : null,
                    'project_export_failed' => $project !== null ? "/w/{$ws['slug']}/p/{$project['id']}" : null,
                    default => ProjectLine::is((string) $n->kind) && $project !== null ? ProjectLine::path((string) $n->kind, $ws['slug'], $project['id'], $data) : null,
                },
                'project' => $project,
                'status' => is_string($data['status'] ?? null) ? $data['status'] : null,
                'excerpt' => $data['excerpt'] ?? null,
                // Someone without a name (an erased account) is not named: the line has no "with" then.
                'with' => is_string($data['with_sub'] ?? null) && ($people[$data['with_sub']] ?? '') !== '' ? ['name' => $people[$data['with_sub']], 'others' => (int) ($data['with_others'] ?? 0)] : null,
                // An infected file's name (H65 3: the line names it).
                'file' => is_string($data['file'] ?? null) ? $data['file'] : null,
                // M6.13 (H57 4): the doc page a mention was written in.
                'doc' => is_string($data['doc_title'] ?? null) ? $data['doc_title'] : null,
                // M7.7: the webhook endpoint a line is about (host and path only).
                'endpoint' => is_string($data['endpoint'] ?? null) ? $data['endpoint'] : null,
                // M7.8: the automation rule a line is about (its name when it was written) and why it paused.
                'rule' => is_string($data['rule'] ?? null) ? $data['rule'] : null,
                'reason' => is_string($data['reason'] ?? null) ? $data['reason'] : null,
                // M6.6 E4: a comment on a proofing pin (the image's name and the pin's number).
                'pin' => is_array($data['pin'] ?? null) ? ['file' => (string) ($data['pin']['file'] ?? ''), 'number' => (int) ($data['pin']['number'] ?? 0)] : null,
                'due_on' => $data['due_on'] ?? null,
                'due_at' => $data['due_at'] ?? null,
                // M6.10 extra 6: written while its project was muted (Inbox only — the summary leaves it out).
                'muted' => (bool) ($data['muted'] ?? false),
                'read' => $n->read_at !== null,
                'archived' => $n->archived_at !== null,
                'created_at' => (new \DateTimeImmutable((string) $n->created_at))->format(DATE_ATOM),
            ];
        }

        return [
            'items' => $items,
            'unread' => $this->unread($sub),
            'next_cursor' => $next ? base64_encode($next->created_at.'|'.$next->id) : null,
        ];
    }

    /**
     * The line's task: its title and state, and — M6.10 (Figma 153:25744) — what an inline approval
     * decision needs (type, status, version, the one asked, the request note).
     *
     * @param  array<string, array{title: string, completed: bool, type: string, approval_status: string|null, version: int, assignee_sub: string|null, assignees: list<string>, note: string|null, decided_by: string|null, decided_at: string|null, comment: string|null}>  $titles
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function taskOf(string $id, array $titles, array $data): array
    {
        $t = $titles[$id] ?? null;

        return [
            'id' => $id,
            'title' => $t['title'] ?? (string) ($data['title'] ?? ''),
            'completed' => $t['completed'] ?? false,
            'type' => $t['type'] ?? 'task',
            'approval_status' => $t['approval_status'] ?? null,
            'version' => $t['version'] ?? null,
            'assignee_sub' => $t['assignee_sub'] ?? null,
            // M7.2a: any assignee may decide an approval (owner, 2026-12-02).
            'assignees' => $t['assignees'] ?? [],
            'note' => $t['note'] ?? null,
            'approval_decided_by' => $t['decided_by'] ?? null,
            'approval_decided_at' => $t['decided_at'] ?? null,
            'approval_comment' => $t['comment'] ?? null,
        ];
    }

    /**
     * The projects status lines are about, that I may see now: id → {id, name}.
     *
     * @param  list<object>  $rows
     * @param  array<string, array{id: string, slug: string, name: string, role: string}>  $byId
     * @return array<string, array{id: string, name: string}>
     */
    private function projectsOf(string $sub, array $rows, array $byId): array
    {
        $wanted = [];
        foreach ($rows as $n) {
            $data = json_decode((string) $n->data, true) ?: [];
            if (ProjectLine::is((string) $n->kind) && is_string($data['project_id'] ?? null) && isset($byId[(string) $n->workspace_id])) {
                $wanted[(string) $n->workspace_id][] = $data['project_id'];
            }
        }
        $out = [];
        foreach ($wanted as $workspaceId => $ids) {
            $role = $byId[$workspaceId]['role'];
            $this->scope->run(WorkspaceContext::scoped($sub, $workspaceId, $role), function () use ($ids, &$out): void {
                $visible = $this->access->rolesFor(app(WorkspaceContext::class), array_values(array_unique($ids)));
                foreach ($this->projectNames->of(array_keys($visible), [])['projects'] as $id => $p) {
                    $out[$id] = ['id' => $id, 'name' => $p['name']];
                }
            });
        }

        return $out;
    }

    /** @return array<string, int> workspace id → unread (the workspace switcher's dots) */
    public function unreadByWorkspace(string $sub): array
    {
        $counts = [];
        foreach ($this->unreadRows($sub) as $row) {
            $counts[(string) $row->workspace_id] = ($counts[(string) $row->workspace_id] ?? 0) + 1;
        }

        return $counts;
    }

    /** The badge on "Inbox": unread, not done, not snoozed — and only lines the list would show. */
    public function unread(string $sub): int
    {
        return count($this->unreadRows($sub));
    }

    /**
     * Unread lines about what I may still see (a task may have turned private since): the counts
     * never tell about activity the list hides.
     *
     * @return list<object>
     */
    private function unreadRows(string $sub): array
    {
        $rows = $this->db->table('notifications')->where('sub', $sub)->whereNull('read_at')->whereNull('archived_at')
            ->where(fn ($s) => $s->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()))
            ->orderByDesc('created_at')->limit(1000)->get(['id', 'workspace_id', 'task_id', 'kind', 'data']);
        $taskIds = $rows->pluck('task_id')->filter()->map(fn ($id): string => (string) $id)->unique()->values()->all();
        $memberships = $this->workspaces->handle($sub);
        $visible = $taskIds === [] ? [] : $this->tasks->visibleWorkspaces($sub, $memberships, $taskIds);
        $projects = $this->projectsOf($sub, $rows->all(), array_column($memberships, null, 'id'));

        return $rows->filter(function (object $r) use ($visible, $projects): bool {
            if (ProjectLine::is((string) $r->kind)) {
                $projectId = (json_decode((string) $r->data, true) ?: [])['project_id'] ?? null;

                return is_string($projectId) && isset($projects[$projectId]);
            }

            return $r->task_id === null || isset($visible[(string) $r->task_id]);
        })->values()->all();
    }
}

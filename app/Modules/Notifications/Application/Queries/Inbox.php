<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Tasks\Application\Queries\MyDay;
use App\Modules\Tasks\Application\Queries\TaskFacts;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use Illuminate\Database\ConnectionInterface;

/**
 * One person's Inbox across every workspace they belong to (spec 10, Figma 112:2959). Read in the
 * personal scope; a line about a task they can no longer see is left out (not even its title).
 */
final class Inbox
{
    public const FILTERS = ['all', 'mentions', 'assigned', 'comments', 'due', 'archived'];

    private const KINDS = [
        'mentions' => ['mentioned'], 'comments' => ['commented', 'mentioned'],
        'due' => ['due_today', 'due_tomorrow', 'overdue', 'due_changed', 'reminder'],
        'assigned' => ['assigned', 'approval_approved', 'approval_changes_requested', 'approval_rejected'],
    ];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly MyDay $tasks,
        private readonly TaskFacts $facts,
        private readonly ProfileNames $names,
        private readonly MyWorkspaces $workspaces,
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
        $people = $this->names->of($rows->pluck('actor_sub')->filter(fn ($s) => is_string($s) && ! str_starts_with($s, 'system:'))->map(fn ($s): string => (string) $s)->unique()->values()->all());
        $byId = array_column($memberships, null, 'id');

        $items = [];
        foreach ($rows as $n) {
            if ($n->task_id !== null && ! isset($visible[(string) $n->task_id])) {
                continue;
            }
            $data = json_decode((string) $n->data, true) ?: [];
            $ws = $byId[(string) $n->workspace_id] ?? null;
            $items[] = [
                'id' => (string) $n->id,
                'kind' => (string) $n->kind,
                'workspace' => $ws === null ? null : ['id' => $ws['id'], 'slug' => $ws['slug'], 'name' => $ws['name']],
                'task' => $n->task_id === null ? null : ['id' => (string) $n->task_id, 'title' => $titles[(string) $n->task_id]['title'] ?? (string) ($data['title'] ?? ''), 'completed' => $titles[(string) $n->task_id]['completed'] ?? false],
                'actor' => is_string($n->actor_sub) && ! str_starts_with($n->actor_sub, 'system:') ? ['sub' => $n->actor_sub, 'name' => $people[$n->actor_sub] ?? ''] : null,
                // A line not about a task opens its own page: the import's report, the export list.
                'link' => $ws === null ? null : match ((string) $n->kind) {
                    'import_finished', 'import_failed' => is_string($data['run_id'] ?? null) ? "/w/{$ws['slug']}/import/{$data['run_id']}" : null,
                    'export_ready', 'export_failed' => "/w/{$ws['slug']}/settings/import-export",
                    default => null,
                },
                'excerpt' => $data['excerpt'] ?? null,
                'due_on' => $data['due_on'] ?? null,
                'due_at' => $data['due_at'] ?? null,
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
            ->orderByDesc('created_at')->limit(1000)->get(['id', 'workspace_id', 'task_id']);
        $taskIds = $rows->pluck('task_id')->filter()->map(fn ($id): string => (string) $id)->unique()->values()->all();
        $visible = $taskIds === [] ? [] : $this->tasks->visibleWorkspaces($sub, $this->workspaces->handle($sub), $taskIds);

        return $rows->filter(fn (object $r): bool => $r->task_id === null || isset($visible[(string) $r->task_id]))->values()->all();
    }
}

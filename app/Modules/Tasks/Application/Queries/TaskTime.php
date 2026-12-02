<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.4 T5 (Figma 142:21718): what the task panel shows of time — the estimate, the time logged on the
 * task and its subtasks (dev note 1: everyone's, finished entries), and the entries themselves:
 * a person reads their own, the project admin reads everyone's (spec 23.4).
 */
final class TaskTime
{
    private const MAX_ENTRIES = 100;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $access,
        private readonly ProfileNames $people,
        private readonly AsMember $asMember,
    ) {}

    /**
     * M7.4 (Table view): the time logged on each task and its live subtasks — everyone's finished
     * entries, as the panel's total (dev note 1 of 142:21718). One query for a page of rows (no N+1);
     * the caller has already decided the tasks are visible.
     *
     * @param  list<string>  $taskIds
     * @return array<string, int> task id → minutes (tasks without time are left out)
     */
    public function loggedFor(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $rows = $this->db->select(
            'with recursive tree(root, id) as (
                select t.id, t.id from tasks t where t.id = any(?::text[])
                union all
                select tree.root, c.id from tasks c join tree on c.parent_id = tree.id where c.deleted_at is null
            )
            select tree.root, sum(e.minutes) as minutes
            from tree join time_entries e on e.task_id = tree.id
            where e.minutes is not null
            group by tree.root',
            ['{'.implode(',', $taskIds).'}'],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->root] = (int) $row->minutes;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function summary(WorkspaceContext $context, string $taskId): array
    {
        $role = $this->access->roleForId($context, $taskId) ?? throw new ResourceNotFound;
        $task = $this->db->table('tasks')->where('id', $taskId)->first(['id', 'estimate_minutes']) ?? throw new ResourceNotFound;
        // M6.10 (dev note 1 of 155:26242): a workspace owner or admin reads — and edits — everyone's too.
        $wsAdmin = in_array($context->role, ['owner', 'admin'], true);
        $seesAll = $role === ProjectRole::Admin || $wsAdmin;

        // The task and every live subtask below it (dev note 1).
        $totals = $this->db->selectOne(
            'with recursive tree as (
                select t.id from tasks t where t.id = ?
                union all
                select c.id from tasks c join tree on c.parent_id = tree.id where c.deleted_at is null
            )
            select coalesce(sum(e.minutes), 0) as total,
                   coalesce(sum(e.minutes) filter (where e.task_id = ?), 0) as own_task,
                   coalesce(sum(e.minutes) filter (where e.sub = ?), 0) as mine
            from time_entries e join tree on tree.id = e.task_id
            where e.minutes is not null',
            [$taskId, $taskId, $context->sub],
        );

        $query = $this->db->table('time_entries')->where('task_id', $taskId);
        if (! $seesAll) {
            $query->where('sub', $context->sub);
        }
        $rows = $query->orderByRaw('(ended_at is null and source = ?) desc', ['timer'])
            ->orderByDesc('spent_on')->orderByRaw('started_at desc nulls last')->orderByDesc('id')
            ->limit(self::MAX_ENTRIES)->get()->all();
        $names = $this->people->of(array_values(array_unique(array_map(fn (object $r): string => (string) $r->sub, $rows))));
        $running = $this->db->table('time_entries')->where('task_id', $taskId)->where('sub', $context->sub)->where('source', 'timer')->whereNull('ended_at')->first();

        return [
            'task_id' => $taskId,
            'estimate_minutes' => $task->estimate_minutes === null ? null : (int) $task->estimate_minutes,
            'total_minutes' => (int) $totals->total,
            'task_minutes' => (int) $totals->own_task,
            'subtasks_minutes' => (int) $totals->total - (int) $totals->own_task,
            'my_minutes' => (int) $totals->mine,
            'can_log' => $role->canComment(),
            'sees_all' => $seesAll,
            'workspace_admin' => $wsAdmin,
            'running' => $running === null ? null : self::view($running, $names[(string) $running->sub] ?? '', $context->sub),
            'entries' => array_map(fn (object $r): array => [
                ...self::view($r, $names[(string) $r->sub] ?? '', $context->sub),
                'can_edit' => (string) $r->sub === $context->sub || $wsAdmin,
                'can_delete' => (string) $r->sub === $context->sub,
            ], $rows),
        ];
    }

    /** @return array<string, mixed> one entry, for its author */
    public function entryView(WorkspaceContext $context, string $entryId): array
    {
        $row = $this->db->table('time_entries')->where('id', $entryId)->first() ?? throw new ResourceNotFound;

        return self::view($row, $this->people->of([(string) $row->sub])[(string) $row->sub] ?? '', $context->sub);
    }

    /**
     * The person's running timer as the topbar shows it on a page of this workspace: the task's
     * title only when it runs here, on a task they still see; anywhere else just "elsewhere".
     *
     * @return array{id: string|null, task_id: string|null, title: string|null, started_at: string, elsewhere: bool}|null
     */
    public function running(string $sub, ?WorkspaceContext $context): ?array
    {
        $where = $this->db->selectOne('select * from venttask_running_timer(?)', [$sub]);
        if ($where === null) {
            return null;
        }
        $startedAt = CarbonImmutable::parse((string) $where->started_at)->utc()->toIso8601ZuluString();
        $taskId = trim((string) $where->task_id);
        if ($context !== null && $context->isScoped() && trim((string) $where->workspace_id) === $context->workspaceId
            && $this->access->roleForId($context, $taskId) !== null) {
            $title = $this->db->table('tasks')->where('id', $taskId)->value('title');

            return ['id' => trim((string) $where->id), 'task_id' => $taskId, 'title' => is_string($title) ? $title : null, 'started_at' => $startedAt, 'elsewhere' => false];
        }

        return ['id' => null, 'task_id' => null, 'title' => null, 'started_at' => $startedAt, 'elsewhere' => true];
    }

    /**
     * M6.10 (Figma 155:26137): where my own timer runs, told to me — the workspace (when I am still
     * its member) and the task (when I still see it), for "Timer running in …" and "Open it". Never
     * anything of a workspace I have left.
     *
     * @return array{workspace: array{name: string, slug: string}|null, task_id: string|null, started_at: string}|null
     */
    public function mine(string $sub): ?array
    {
        $where = $this->db->selectOne('select * from venttask_running_timer(?)', [$sub]);
        if ($where === null) {
            return null;
        }
        $startedAt = CarbonImmutable::parse((string) $where->started_at)->utc()->toIso8601ZuluString();
        $found = $this->asMember->run($sub, trim((string) $where->workspace_id), function (WorkspaceContext $there) use ($where): array {
            $ws = $this->db->table('workspaces')->where('id', $there->workspaceId)->first(['name', 'slug']);
            $taskId = trim((string) $where->task_id);

            return [
                'workspace' => $ws === null ? null : ['name' => (string) $ws->name, 'slug' => (string) $ws->slug],
                'task_id' => $this->access->roleForId($there, $taskId) !== null ? $taskId : null,
            ];
        });

        return ['workspace' => $found['workspace'] ?? null, 'task_id' => $found['task_id'] ?? null, 'started_at' => $startedAt];
    }

    /** @return array<string, mixed> */
    private static function view(object $r, string $name, string $me): array
    {
        $at = fn (mixed $v): ?string => $v === null ? null : CarbonImmutable::parse((string) $v)->utc()->toIso8601ZuluString();

        return [
            'id' => trim((string) $r->id),
            'task_id' => trim((string) $r->task_id),
            'sub' => (string) $r->sub,
            'name' => $name,
            'mine' => (string) $r->sub === $me,
            'source' => (string) $r->source,
            'spent_on' => substr((string) $r->spent_on, 0, 10),
            'started_at' => $at($r->started_at),
            'ended_at' => $at($r->ended_at),
            'minutes' => $r->minutes === null ? null : (int) $r->minutes,
            'running' => $r->source === 'timer' && $r->ended_at === null,
            'note' => $r->note === null ? null : (string) $r->note,
        ];
    }
}

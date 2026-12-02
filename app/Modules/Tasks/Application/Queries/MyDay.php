<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;

/**
 * My Day (spec 6, 5.5): across every active membership (or one), the tasks assigned to me and the
 * ones I planned for a day, in four blocks — Overdue, Today (+ done today), Next 7 days, Later.
 * Runs in the personal scope (RLS: my workspaces only); inside each workspace the same visibility
 * as everywhere (TaskAccess with my role there): a guest sees only shared projects' tasks.
 * M6.10 (Figma 153:25694 dev note 2): a rejected approval I asked for stays on my day with the
 * reason; `people` names who asked and who decided the approvals listed.
 */
final class MyDay
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $access,
        private readonly ProjectAccess $projects,
        private readonly ProjectNames $names,
        private readonly UserClock $clock,
        private readonly ProfileNames $people,
    ) {}

    /**
     * @param  list<array{id: string, slug: string, name: string, role: string}>  $memberships
     * @return array{today: string, blocks: array<string, list<array<string, mixed>>>, summary: array{done: int, total: int}, people: array<string, string>}
     */
    public function handle(string $sub, array $memberships, ?string $workspaceId = null): array
    {
        $zone = $this->clock->timeZone($sub);
        $today = $this->clock->today($sub);
        $todayIso = $today->format('Y-m-d');
        $weekEnd = $today->modify('+7 days')->format('Y-m-d');
        $dayStartUtc = $today->setTimezone(new DateTimeZone('UTC'));

        $chosen = array_values(array_filter($memberships, fn (array $m): bool => $workspaceId === null || $m['id'] === $workspaceId));
        $blocks = ['overdue' => [], 'today' => [], 'done' => [], 'next' => [], 'later' => []];
        if ($chosen === []) {
            return ['today' => $todayIso, 'blocks' => $blocks, 'summary' => ['done' => 0, 'total' => 0], 'people' => []];
        }

        [$visibleSql, $bindings, $contexts] = $this->visibility($sub, $chosen);

        // The personal scope has no project roles of its own: visibility is the clause above.
        $rows = Task::query()->withoutGlobalScope('visible')
            ->leftJoin('my_day_entries as e', function ($join) use ($sub): void {
                $join->on('e.task_id', '=', 'tasks.id')->where('e.sub', '=', $sub);
            })
            // M7.2a: any of its assignees, not only the primary.
            ->where(fn ($q) => $q->whereExists(fn ($a) => $a->selectRaw('1')->from('task_assignees as ta')->whereColumn('ta.task_id', 'tasks.id')->where('ta.sub', $sub))->orWhereNotNull('e.id')
                ->orWhere(fn ($r) => $r->where('tasks.type', 'approval')->where('tasks.created_by', $sub)->where('tasks.approval_status', 'rejected')))
            ->where(fn ($q) => $q->whereNull('tasks.completed_at')->orWhere('tasks.completed_at', '>=', $dayStartUtc))
            ->whereRaw($visibleSql, $bindings)
            ->select('tasks.*', 'e.my_day_date as planned_on', 'e.position as day_position')
            // The cut, if any, falls on the far end: dated work first, the undated last.
            ->orderByRaw('coalesce(e.my_day_date, tasks.due_on, (tasks.due_at at time zone ?)::date) asc nulls last', [$zone->getName()])
            ->orderBy('tasks.id')
            ->limit(1000)->get();
        Task::loadAssignees($rows);

        $chips = $this->projectChips($rows->all(), $contexts);
        $byId = array_column($chosen, null, 'id');

        foreach ($rows as $task) {
            $due = $task->due_on?->format('Y-m-d') ?? $task->due_at?->setTimezone($zone)->format('Y-m-d');
            $planned = $task->getAttribute('planned_on') !== null ? substr((string) $task->getAttribute('planned_on'), 0, 10) : null;
            $item = [
                ...TaskView::fields($task),
                'workspace' => ['id' => $task->workspace_id, 'slug' => $byId[$task->workspace_id]['slug'] ?? '', 'name' => $byId[$task->workspace_id]['name'] ?? ''],
                'project' => $chips[$task->id] ?? null,
                'due_date' => $due,
                'my_day' => $planned === null ? null : ['date' => $planned, 'carried' => $planned < $todayIso, 'position' => $task->getAttribute('day_position')],
            ];

            $todayish = ($planned !== null && $planned <= $todayIso) || ($due !== null && $due <= $todayIso);
            if ($task->completed_at !== null) {
                // Done today counts for today only if it belonged to today (planned or due by today).
                if ($todayish) {
                    $blocks['done'][] = $item;
                }
            } elseif ($due !== null && $due < $todayIso && in_array($sub, $task->assignees(), true) && ($planned === null || $planned > $todayIso)) {
                $blocks['overdue'][] = $item;
            } elseif (($planned !== null && $planned <= $todayIso) || $due === $todayIso) {
                $blocks['today'][] = $item;
            } elseif (($next = min(array_filter([$planned, $due], fn (?string $d): bool => $d !== null && $d > $todayIso) ?: ['9999-12-31'])) <= $weekEnd) {
                // The earlier of my plan and the deadline decides the day: a deadline this week is not hidden by a later plan.
                $blocks['next'][] = ['day' => $next, ...$item];
            } else {
                $blocks['later'][] = $item;
            }
        }

        // Today in my own order (planned ones), then by time; the rest by date.
        usort($blocks['today'], fn (array $a, array $b): int => [$a['my_day']['position'] ?? '~', $a['due_at'] ?? '~', $a['id']] <=> [$b['my_day']['position'] ?? '~', $b['due_at'] ?? '~', $b['id']]);
        foreach (['overdue', 'next', 'later'] as $block) {
            usort($blocks[$block], fn (array $a, array $b): int => [$a['day'] ?? $a['due_date'] ?? '9999', $a['id']] <=> [$b['day'] ?? $b['due_date'] ?? '9999', $b['id']]);
        }

        $subs = [];
        foreach ($rows as $task) {
            if ($task->type === 'approval') {
                $subs[] = $task->created_by;
                $subs[] = $task->approval_decided_by;
            }
        }

        return [
            'today' => $todayIso,
            'blocks' => $blocks,
            'people' => $this->people->of(array_values(array_unique(array_filter($subs, 'is_string')))),
            'summary' => ['done' => count($blocks['done']), 'total' => count($blocks['done']) + count($blocks['today'])],
        ];
    }

    /**
     * One visibility clause per workspace, each with my role there (TaskAccess, ADR-0003).
     *
     * @param  list<array{id: string, slug: string, name: string, role: string}>  $memberships
     * @return array{0: string, 1: list<string>, 2: array<string, WorkspaceContext>}
     */
    private function visibility(string $sub, array $memberships): array
    {
        $clauses = [];
        $bindings = [];
        $contexts = [];
        foreach ($memberships as $m) {
            $contexts[$m['id']] = WorkspaceContext::scoped($sub, $m['id'], $m['role']);
            [$sql, $b] = $this->access->visibleSql($contexts[$m['id']], 'tasks');
            $clauses[] = "(tasks.workspace_id = ? and {$sql})";
            $bindings = [...$bindings, $m['id'], ...$b];
        }

        return ['('.implode(' or ', $clauses).')', $bindings, $contexts];
    }

    /**
     * Which of these tasks I can see, and in which workspace: task id → workspace id.
     *
     * @param  list<array{id: string, slug: string, name: string, role: string}>  $memberships
     * @param  list<string>  $taskIds
     * @return array<string, string>
     */
    public function visibleWorkspaces(string $sub, array $memberships, array $taskIds): array
    {
        if ($memberships === [] || $taskIds === []) {
            return [];
        }
        [$sql, $bindings] = $this->visibility($sub, $memberships);

        return Task::query()->withoutGlobalScope('visible')->whereIn('tasks.id', $taskIds)->whereRaw($sql, $bindings)
            ->pluck('workspace_id', 'id')->map(fn ($w): string => (string) $w)->all();
    }

    /**
     * The first project of each task the person can see there (the row's chip), two queries in all.
     *
     * @param  list<Task>  $tasks
     * @param  array<string, WorkspaceContext>  $contexts
     * @return array<string, array{id: string, name: string, color: string|null}>
     */
    public function projectChips(array $tasks, array $contexts): array
    {
        $roots = array_values(array_unique(array_map(fn (Task $t): string => $t->root_id, $tasks)));
        if ($roots === []) {
            return [];
        }
        $placements = $this->db->table('project_tasks')->whereIn('task_id', $roots)->orderBy('created_at')->orderBy('id')
            ->get(['task_id', 'project_id', 'workspace_id']);
        $visible = [];
        foreach ($placements->groupBy('workspace_id') as $workspaceId => $rows) {
            if (isset($contexts[(string) $workspaceId])) {
                $visible += $this->projects->rolesFor($contexts[(string) $workspaceId], $rows->pluck('project_id')->map(fn ($id): string => (string) $id)->all());
            }
        }
        $names = $this->names->of(array_map('strval', array_keys($visible)), [])['projects'];

        $firstOfRoot = [];
        foreach ($placements as $p) {
            if (isset($visible[(string) $p->project_id]) && ! isset($firstOfRoot[(string) $p->task_id])) {
                $firstOfRoot[(string) $p->task_id] = ['id' => (string) $p->project_id, ...$names[(string) $p->project_id]];
            }
        }
        $chips = [];
        foreach ($tasks as $t) {
            if (isset($firstOfRoot[$t->root_id])) {
                $chips[$t->id] = $firstOfRoot[$t->root_id];
            }
        }

        return $chips;
    }
}

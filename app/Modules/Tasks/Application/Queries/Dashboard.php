<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Tasks\Domain\Contracts\LoggedTime;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.3 N9 — the Dashboard (Figma 141:21924 + dev notes), for one project or the whole workspace
 * (optionally one project of it). Its numbers are the list's: the top-level tasks placed in the
 * projects the viewer can see (rule 2), never one more. A read-only query: the burn-up is drawn from
 * created_at / completed_at, there is no snapshot table.
 *
 * Cached for 5 minutes per viewer, language, day and the set of projects they can see; any task
 * change in the workspace starts a new generation (Dashboard::invalidate), so it is recalculated.
 */
final class Dashboard
{
    public const BURNUP_DAYS = 30;

    private const TTL = 300;

    private const MAX_ROWS = 8;

    private const MAX_MILESTONES = 8;

    /** M6.10: the estimate-vs-logged card shows at most this many tasks. */
    public const MAX_TIME_TASKS = 8;

    /**
     * "Estimated vs logged" per person: the estimate of the tasks they are assigned (each in full), the
     * minutes they logged themselves — someone who only logged time is a row too; null = unassigned.
     *
     * @param  list<object>  $byAssignee
     * @param  array<string, int>  $loggedBySub  author → minutes
     * @param  callable(?string): array{sub: string|null, name: string|null}  $person
     * @return list<array<string, mixed>>
     */
    private function timeByPerson(array $byAssignee, array $loggedBySub, callable $person): array
    {
        $rows = [];
        foreach ($byAssignee as $r) {
            $sub = $r->sub === null ? null : (string) $r->sub;
            $logged = $sub === null ? 0 : ($loggedBySub[$sub] ?? 0);
            if ($r->estimate !== null || $logged > 0) {
                $rows[$sub ?? ''] = [...$person($sub), 'estimate_minutes' => (int) ($r->estimate ?? 0), 'logged_minutes' => $logged];
            }
        }
        foreach ($loggedBySub as $sub => $minutes) {
            if (! isset($rows[(string) $sub]) && $minutes > 0) {
                $rows[(string) $sub] = [...$person((string) $sub), 'estimate_minutes' => 0, 'logged_minutes' => $minutes];
            }
        }

        return array_values($rows);
    }

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
        private readonly ProjectNames $names,
        private readonly ProjectSections $sections,
        private readonly ProfileNames $people,
        private readonly UserClock $clock,
        private readonly LoggedTime $logged,
        private readonly Cache $cache,
    ) {}

    /** A task changed in this workspace: every cached Dashboard of it is stale. */
    public function invalidate(string $workspaceId): void
    {
        $key = self::generationKey($workspaceId);
        if (! $this->cache->has($key)) {
            $this->cache->forever($key, 1);
        }
        $this->cache->increment($key);
    }

    /**
     * M6.12: a purged workspace leaves nothing in the cache — its generation counter goes (the cached
     * Dashboards themselves expire within TTL and are keyed by that generation, so none is served again).
     */
    public function forget(string $workspaceId): void
    {
        $this->cache->forget(self::generationKey($workspaceId));
    }

    /** @return array<string, mixed> */
    public function handle(WorkspaceContext $context, ?string $projectId): array
    {
        $ids = $this->projectIds($context, $projectId);
        $zone = $this->clock->timeZone($context->sub);
        $today = CarbonImmutable::now($zone)->startOfDay();
        $key = implode(':', [
            'dashboard', $context->workspaceId, $context->sub, app()->getLocale(), $zone->getName(), $today->format('Y-m-d'),
            $projectId ?? 'all', sha1(implode(',', $ids)), (int) $this->cache->get(self::generationKey((string) $context->workspaceId), 0),
        ]);

        /** @var array<string, mixed> */
        return $this->cache->remember($key, self::TTL, fn (): array => $this->compute($context, $projectId, $ids, $today));
    }

    private static function generationKey(string $workspaceId): string
    {
        return "dashboard-gen:{$workspaceId}";
    }

    /** @return list<string> the projects counted: the one asked for, or every live one the viewer sees */
    private function projectIds(WorkspaceContext $context, ?string $projectId): array
    {
        if ($projectId !== null) {
            if ($this->projects->roleFor($context, $projectId) === null) {
                throw new ResourceNotFound;
            }

            return [$projectId];
        }
        [$sql, $bindings] = $this->projects->visibleSql($context, 'p');

        return array_map(fn (object $r): string => trim((string) $r->id), $this->db->select(
            "select p.id from projects p where p.workspace_id = ? and p.archived_at is null and {$sql} order by p.id",
            [$context->workspaceId, ...$bindings],
        ));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private function compute(WorkspaceContext $context, ?string $projectId, array $ids, CarbonImmutable $today): array
    {
        $now = CarbonImmutable::now();
        $weekStartDay = $this->clock->weekStart($context->sub, app()->getLocale());
        $back = ((int) $today->format('w') - $weekStartDay + 7) % 7;
        $weekStart = $today->subDays($back);
        $prevWeekStart = $weekStart->subDays(7);
        // The tasks counted: top-level, live, placed in one of the projects (a task in two counts once).
        // Two plain index lookups, as the board does (a semi-join's plan depends on table statistics):
        // the placements of these projects, then those tasks by primary key.
        $placements = $this->db->table('project_tasks')->whereIn('project_id', $ids === [] ? [''] : $ids)->get(['task_id', 'project_id', 'section_id'])->all();
        $placed = array_values(array_unique(array_map(fn (object $p): string => trim((string) $p->task_id), $placements)));
        $scope = 'with scope as materialized (
            select t.id, t.title, t.type, t.assignee_sub, t.priority, t.due_on, t.due_at, t.created_at, t.completed_at, t.estimate_minutes
            from tasks t
            where t.id = any(?::char(26)[]) and t.workspace_id = ? and t.deleted_at is null and t.parent_id is null)';
        $base = ['{'.implode(',', $placed).'}', $context->workspaceId];
        $overdue = '(s.completed_at is null and (s.due_on < ?::date or s.due_at < ?))';
        $overdueBindings = [$today->format('Y-m-d'), $now->toIso8601ZuluString()];

        $kpi = $this->db->selectOne(
            "{$scope} select
                count(*) filter (where s.completed_at is null) as open,
                count(*) filter (where s.created_at <= ? and (s.completed_at is null or s.completed_at > ?)) as open_week_ago,
                count(*) filter (where s.completed_at >= ?) as done_this_week,
                count(*) filter (where s.completed_at >= ? and s.completed_at < ?) as done_last_week,
                count(*) filter (where {$overdue}) as overdue,
                count(*) filter (where {$overdue} and s.priority in ('high', 'urgent')) as overdue_high,
                count(*) as total,
                count(*) filter (where s.completed_at is not null) as done,
                sum(s.estimate_minutes) as estimate
             from scope s",
            [...$base, $now->subDays(7), $now->subDays(7), $weekStart->utc(), $prevWeekStart->utc(), $weekStart->utc(), ...$overdueBindings, ...$overdueBindings],
        );

        // By section (one project) or by project (the workspace): the placements, counted in PHP.
        $done = [];
        foreach ($this->db->select("{$scope} select s.id, s.completed_at is not null as done from scope s", $base) as $r) {
            $done[trim((string) $r->id)] = (bool) $r->done;
        }
        $groups = [];
        foreach ($placements as $p) {
            $task = trim((string) $p->task_id);
            if (! isset($done[$task])) {
                continue; // deleted, or a subtask
            }
            $key = $projectId !== null ? ($p->section_id === null ? '' : trim((string) $p->section_id)) : trim((string) $p->project_id);
            $groups[$key] ??= ['open' => 0, 'done' => 0];
            $groups[$key][$done[$task] ? 'done' : 'open']++;
        }

        // ADR-0027: a task counts for each of its assignees, as in the Workload (null = unassigned).
        $byAssignee = $this->db->select(
            "{$scope} select a.sub as sub, count(*) filter (where s.completed_at is null) as open, count(*) filter (where {$overdue}) as overdue,
                    sum(s.estimate_minutes) as estimate
             from scope s left join task_assignees a on a.task_id = s.id group by a.sub",
            [...$base, ...$overdueBindings],
        );

        // Burn-up: per day of the viewer's calendar, how many existed (scope) and how many were done by its end.
        $first = $today->subDays(self::BURNUP_DAYS - 1);
        $zoneName = $today->getTimezone()->getName();
        $burnup = $this->db->select(
            "{$scope},
             days as (select generate_series(?::date, ?::date, interval '1 day')::date as day),
             made as (select (s.created_at at time zone ?)::date as day, count(*) as n from scope s group by 1),
             closed as (select (s.completed_at at time zone ?)::date as day, count(*) as n from scope s where s.completed_at is not null group by 1)
             select d.day,
                    (select coalesce(sum(m.n), 0) from made m where m.day <= d.day) as scope,
                    (select coalesce(sum(c.n), 0) from closed c where c.day <= d.day) as done
             from days d order by d.day",
            [...$base, $first->format('Y-m-d'), $today->format('Y-m-d'), $zoneName, $zoneName],
        );

        $milestones = $this->db->select(
            "{$scope} select s.id, s.title, s.due_on, s.due_at, s.completed_at is not null as done,
                    {$overdue} as overdue,
                    (s.completed_at is null and coalesce(s.due_on, (s.due_at at time zone ?)::date) between ?::date and ?::date
                      and exists (select 1 from scope o where o.type <> 'milestone' and o.completed_at is null
                                  and coalesce(o.due_on, (o.due_at at time zone ?)::date) <= coalesce(s.due_on, (s.due_at at time zone ?)::date))) as at_risk
             from scope s where s.type = 'milestone'
             order by coalesce(s.due_on, (s.due_at at time zone ?)::date) nulls last, s.id limit ".self::MAX_MILESTONES,
            [...$base, ...$overdueBindings, $today->getTimezone()->getName(), $today->format('Y-m-d'), $today->addDays(7)->format('Y-m-d'),
                $today->getTimezone()->getName(), $today->getTimezone()->getName(), $today->getTimezone()->getName()],
        );

        // T5 (M6.4): logged time, only once it exists; the cards keep their empty state until then.
        $loggedByTask = $this->logged->enabled() ? $this->logged->minutesFor($context, array_map('strval', array_keys($done))) : null;
        // M7.2a (owner, 2026-12-02): per person, logged time counts for whoever logged it (the time
        // entry's author); the estimate counts in full for every assignee.
        $loggedBySub = $loggedByTask === null ? null : $this->logged->minutesByAuthor($context, array_map('strval', array_keys($done)));
        $timeByTask = null;
        if ($loggedByTask !== null) {
            $timeByTask = [];
            foreach ($this->db->select("{$scope} select s.id, s.title, s.estimate_minutes from scope s", $base) as $r) {
                $id = trim((string) $r->id);
                $logged = $loggedByTask[$id] ?? 0;
                if ($r->estimate_minutes !== null || $logged > 0) {
                    $timeByTask[] = ['id' => $id, 'title' => (string) $r->title, 'estimate_minutes' => $r->estimate_minutes === null ? null : (int) $r->estimate_minutes, 'logged_minutes' => $logged];
                }
            }
            // M6.10 (Figma 154:26144): over-runs first (by how much), then the biggest; at most eight.
            usort($timeByTask, function (array $a, array $b): int {
                $over = fn (array $r): int => $r['estimate_minutes'] === null ? 0 : max(0, $r['logged_minutes'] - $r['estimate_minutes']);

                return [$over($b), max($b['estimate_minutes'] ?? 0, $b['logged_minutes'])] <=> [$over($a), max($a['estimate_minutes'] ?? 0, $a['logged_minutes'])];
            });
            $timeByTask = array_slice($timeByTask, 0, self::MAX_TIME_TASKS);
        }

        $subs = array_values(array_unique([...array_filter(array_map(fn (object $r): ?string => $r->sub === null ? null : (string) $r->sub, $byAssignee)), ...array_map('strval', array_keys($loggedBySub ?? []))]));
        $names = $this->people->of($subs);
        $person = fn (?string $sub): array => ['sub' => $sub, 'name' => $sub === null ? null : ($names[$sub] ?? '')];
        $rank = function (string $field) use ($byAssignee, $person): array {
            $rows = array_values(array_filter($byAssignee, fn (object $r): bool => (int) $r->{$field} > 0));
            usort($rows, fn (object $a, object $b): int => [(int) $b->{$field}, (string) $a->sub] <=> [(int) $a->{$field}, (string) $b->sub]);
            $top = array_slice($rows, 0, self::MAX_ROWS);
            $rest = array_sum(array_map(fn (object $r): int => (int) $r->{$field}, array_slice($rows, self::MAX_ROWS)));

            return ['rows' => array_map(fn (object $r): array => [...$person($r->sub === null ? null : (string) $r->sub), 'count' => (int) $r->{$field}], $top), 'others' => $rest];
        };

        return [
            'scope' => $projectId === null ? 'workspace' : 'project',
            'project_id' => $projectId,
            'today' => $today->format('Y-m-d'),
            'kpi' => [
                'open' => (int) $kpi->open,
                'open_change' => (int) $kpi->open - (int) $kpi->open_week_ago,
                'done_this_week' => (int) $kpi->done_this_week,
                'done_change' => (int) $kpi->done_this_week - (int) $kpi->done_last_week,
                'overdue' => (int) $kpi->overdue,
                'overdue_high' => (int) $kpi->overdue_high,
                'total' => (int) $kpi->total,
                'done' => (int) $kpi->done,
                'estimate_minutes' => $kpi->estimate === null ? null : (int) $kpi->estimate,
                'logged_minutes' => $loggedByTask === null ? null : array_sum($loggedByTask),
            ],
            'groups' => $this->groups($projectId, $groups),
            'open_by_assignee' => $rank('open'),
            'overdue_by_assignee' => $rank('overdue'),
            'time_by_assignee' => $loggedBySub === null ? null : $this->timeByPerson($byAssignee, $loggedBySub, $person),
            'time_by_task' => $timeByTask,
            'burnup' => array_map(fn (object $r): array => ['day' => substr((string) $r->day, 0, 10), 'scope' => (int) $r->scope, 'done' => (int) $r->done], $burnup),
            'milestones' => array_map(fn (object $r): array => [
                'id' => trim((string) $r->id),
                'title' => (string) $r->title,
                'due_on' => $r->due_on === null ? null : substr((string) $r->due_on, 0, 10),
                'due_at' => $r->due_at === null ? null : CarbonImmutable::parse((string) $r->due_at)->utc()->toIso8601ZuluString(),
                'state' => $r->done ? 'done' : ($r->overdue ? 'overdue' : ($r->at_risk ? 'at_risk' : 'upcoming')),
            ], $milestones),
        ];
    }

    /**
     * @param  array<string, array{open: int, done: int}>  $counts  section id ('' = none) or project id → counts
     * @return list<array{id: string|null, name: string|null, open: int, done: int}>
     */
    private function groups(?string $projectId, array $counts): array
    {
        $out = [];
        if ($projectId !== null) {
            foreach ($this->sections->ofProject($projectId) as $section) {
                $c = $counts[$section['id']] ?? ['open' => 0, 'done' => 0];
                $out[] = ['id' => $section['id'], 'name' => $section['name'], ...$c];
                unset($counts[$section['id']]);
            }
            if (isset($counts[''])) {
                $out[] = ['id' => null, 'name' => null, ...$counts['']]; // "No section"
            }

            return $out;
        }
        $names = $this->names->of(array_keys($counts), [])['projects'];
        foreach ($counts as $id => $c) {
            $out[] = ['id' => (string) $id, 'name' => $names[(string) $id]['name'] ?? '', ...$c];
        }
        usort($out, fn (array $a, array $b): int => [$b['open'] + $b['done'], (string) $a['name']] <=> [$a['open'] + $a['done'], (string) $b['name']]);

        return $out;
    }
}

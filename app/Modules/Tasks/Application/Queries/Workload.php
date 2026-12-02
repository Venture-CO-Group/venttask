<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Application\Queries\OutOfOffice;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.3 N8 — the Workload (Figma 141:21436 + dev notes): people × weeks.
 *
 * - Load: the open tasks assigned to each person, spread evenly over their working days (M6.10: per person, default Mon–Fri)
 *   between start and due (a task with no start sits on its due day; a range of weekend days only,
 *   on the due day). Hours mode sums estimate_minutes (T5); count mode counts a task once in every
 *   week it touches. Tasks without a due date are not scheduled and do not count.
 * - Capacity: member_capacity (default 40 h / week), less the person's out-of-office working days.
 * - Rule 2: only tasks the viewer can see (TaskAccess's rule, via roots()) count; a guest sees only themself.
 */
final class Workload
{
    public const DEFAULT_HOURS = 40;

    /** Monday–Friday as a bit mask of ISO weekdays (Monday = 1 … Sunday = 64) — M6.10. */
    public const DEFAULT_DAYS = 31;

    /** @param  list<int>  $days  ISO weekdays 1–7 */
    public static function maskOf(array $days): int
    {
        return array_reduce($days, fn (int $mask, int $day): int => $mask | (1 << ($day - 1)), 0);
    }

    /** @return list<int> ISO weekdays 1–7, in order */
    public static function daysOf(int $mask): array
    {
        return array_values(array_filter(range(1, 7), fn (int $day): bool => ($mask & (1 << ($day - 1))) !== 0));
    }

    private static function works(int $mask, DateTimeImmutable $day): bool
    {
        return ($mask & (1 << ((int) $day->format('N') - 1))) !== 0;
    }

    public const MAX_WEEKS = 12;

    private const MAX_TASKS = 5000;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
        private readonly WorkspaceMembers $members,
        private readonly OutOfOffice $away,
        private readonly UserClock $clock,
    ) {}

    /** @return array<string, mixed> */
    public function handle(WorkspaceContext $context, ?string $projectId, ?string $from, int $weeks = 6): array
    {
        $projectRole = null;
        if ($projectId !== null) {
            $projectRole = $this->projects->roleFor($context, $projectId);
            if ($projectRole === null) {
                throw new ResourceNotFound;
            }
        }
        $weeks = max(1, min(self::MAX_WEEKS, $weeks));
        $zone = $this->clock->timeZone($context->sub);
        $start = $this->weekStartOf($context, $from !== null ? new DateTimeImmutable($from, $zone) : $this->clock->today($context->sub));
        $end = $start->modify('+'.($weeks * 7 - 1).' days');
        $first = $start->format('Y-m-d');
        $last = $end->format('Y-m-d');

        $guest = $context->role === 'guest';
        $people = $this->people($context, $projectId, $first, $last, $guest);
        // ventSSO subs may be all digits: PHP turns such array keys into integers — back to strings.
        $subs = array_map('strval', array_keys($people));

        $tasks = $this->tasks($context, $projectId, $subs, $first, $last, $zone);
        $capacity = $this->capacityOf($subs);
        $daysOf = $this->workingDaysOf($subs);
        $limits = $this->taskLimitsOf($subs);
        $away = $this->away->rangesFor($subs, $first, $last);

        $rows = [];
        foreach ($people as $sub => $person) {
            $cells = [];
            for ($w = 0; $w < $weeks; $w++) {
                $weekStart = $start->modify('+'.($w * 7).' days');
                $mask = $daysOf[(string) $sub] ?? self::DEFAULT_DAYS;
                [$working, $off] = $this->workingDays($weekStart, $away[$sub] ?? null, $mask);
                $hours = $capacity[$sub] ?? self::DEFAULT_HOURS;
                $cells[] = [
                    'minutes' => 0, 'count' => 0, 'unestimated' => 0,
                    'capacity_minutes' => $working === 0 ? 0 : (int) round($hours * 60 * ($working - $off) / $working),
                    'away' => $off === 0 ? null : ($off >= $working ? 'full' : 'partial'),
                    'tasks' => [],
                ];
            }
            $rows[$sub] = ['sub' => (string) $sub, 'name' => $person['name'], 'guest' => $person['guest'], 'hours_per_week' => $capacity[$sub] ?? self::DEFAULT_HOURS, 'working_days' => self::daysOf($daysOf[(string) $sub] ?? self::DEFAULT_DAYS), 'task_limit' => $limits[(string) $sub] ?? null, 'cells' => $cells];
        }

        $estimated = false;
        foreach ($tasks as $task) {
            // ADR-0027 (owner, 2026-12-02): a task counts in full for every one of its assignees.
            foreach ($task['assignees'] as $sub) {
                if (! isset($rows[$sub])) {
                    continue;
                }
                $estimated = $estimated || $task['estimate_minutes'] !== null;
                foreach ($this->spread($task['start'], $task['due'], $start, $weeks, $daysOf[$sub] ?? self::DEFAULT_DAYS) as $week => $share) {
                    $cell = &$rows[$sub]['cells'][$week];
                    $cell['minutes'] += (int) round(($task['estimate_minutes'] ?? 0) * $share);
                    $cell['count']++;
                    if ($task['estimate_minutes'] === null) {
                        $cell['unestimated']++;
                    }
                    $cell['tasks'][] = $task['id'];
                    unset($cell);
                }
            }
        }

        $weeksOut = [];
        for ($w = 0; $w < $weeks; $w++) {
            $s = $start->modify('+'.($w * 7).' days');
            $weeksOut[] = ['start' => $s->format('Y-m-d'), 'end' => $s->modify('+6 days')->format('Y-m-d')];
        }
        $workspaceRole = (string) $context->role;

        return [
            'from' => $first,
            'weeks' => $weeksOut,
            'default_mode' => $estimated ? 'hours' : 'count',
            'default_hours' => self::DEFAULT_HOURS,
            // Owners and admins set anyone's capacity; a member their own; a guest nobody's.
            'capacity_edit' => in_array($workspaceRole, ['owner', 'admin'], true) ? 'all' : ($workspaceRole === 'member' ? 'self' : 'none'),
            'people' => array_values($rows),
            'tasks' => array_map(fn (array $t): array => array_diff_key($t, ['start' => 0, 'due' => 0]), array_values($tasks)),
            'project_role' => $projectRole?->value,
        ];
    }

    /** The first day of the week holding $day, in the person's own week (Sunday or Monday). */
    private function weekStartOf(WorkspaceContext $context, DateTimeImmutable $day): DateTimeImmutable
    {
        $weekStart = $this->clock->weekStart($context->sub, app()->getLocale());
        $back = ((int) $day->format('w') - $weekStart + 7) % 7;

        return $day->setTime(0, 0)->modify("-{$back} days");
    }

    /**
     * @return array<string, array{name: string, guest: bool}>
     */
    private function people(WorkspaceContext $context, ?string $projectId, string $first, string $last, bool $guest): array
    {
        $members = [];
        foreach ($this->members->handle($context) as $m) {
            $members[$m['sub']] = ['name' => $m['name'], 'guest' => $m['role'] === 'guest'];
        }
        if ($guest || $projectId === null) {
            return $members; // a guest: themself only (WorkspaceMembers); the workspace: everyone
        }

        // A project: its explicit members and whoever has a task in it — of the workspace's people.
        $explicit = $this->db->table('project_members')->where('project_id', $projectId)->pluck('sub')->map(fn ($s): string => (string) $s)->all();
        $assigned = array_map(fn (object $r): string => (string) $r->sub, $this->db->select(
            "select distinct a.sub from tasks t join task_assignees a on a.task_id = t.id
             where t.root_id = any(?::char(26)[]) and t.workspace_id = ? and t.deleted_at is null and t.completed_at is null
               and coalesce(t.due_on, (t.due_at at time zone 'UTC')::date) >= ?::date and coalesce(t.start_on, t.due_on, (t.due_at at time zone 'UTC')::date) <= ?::date",
            [self::pgArray($this->roots($context, $projectId)), $context->workspaceId, $first, $last],
        ));
        $wanted = array_flip([...$explicit, ...$assigned]);

        return array_intersect_key($members, $wanted);
    }

    /**
     * The open, dated tasks of these people that touch the range and the viewer can see.
     *
     * @param  list<string>  $subs
     * @return array<string, array{id: string, title: string, assignee_sub: string, assignees: list<string>, project_id: string|null, start_on: string|null, due_on: string|null, due_at: string|null, estimate_minutes: int|null, version: int, can_edit: bool, start: string, due: string}>
     */
    private function tasks(WorkspaceContext $context, ?string $projectId, array $subs, string $first, string $last, DateTimeZone $zone): array
    {
        if ($subs === []) {
            return [];
        }
        // The viewer's roots (rule 2), then their tasks by root: plain index lookups, as the board does.
        $roots = $this->roots($context, $projectId);
        // due_at is an instant: the viewer's own calendar day decides its week.
        $rows = $this->db->select(
            'select t.id, t.title, t.assignee_sub, t.start_on, t.due_on, t.due_at, t.estimate_minutes, t.version, t.root_id, t.created_by,
                    coalesce(t.due_on, (t.due_at at time zone ?)::date) as due_day,
                    array_to_json(array(select a.sub from task_assignees a where a.task_id = t.id and a.sub = any(?::text[]) order by a.position)) as shown
             from tasks t
             where t.root_id = any(?::char(26)[]) and t.workspace_id = ? and t.deleted_at is null and t.completed_at is null
               and exists (select 1 from task_assignees x where x.task_id = t.id and x.sub = any(?::text[]))
               and (t.due_on is not null or t.due_at is not null)
               and coalesce(t.due_on, (t.due_at at time zone ?)::date) >= ?::date
               and coalesce(t.start_on, t.due_on, (t.due_at at time zone ?)::date) <= ?::date
             order by due_day, t.id
             limit '.self::MAX_TASKS,
            [$zone->getName(), self::pgArray($subs, true), self::pgArray($roots), $context->workspaceId, self::pgArray($subs, true), $zone->getName(), $first, $zone->getName(), $last],
        );
        // Each task's (root's) first project, for the side list's link and the edit right.
        $projectOf = [];
        $rootIds = array_values(array_unique(array_map(fn (object $r): string => trim((string) $r->root_id), $rows)));
        foreach (array_chunk($rootIds, 1000) as $chunk) {
            foreach ($this->db->table('project_tasks')->whereIn('task_id', $chunk)->orderBy('created_at')->orderBy('id')->get(['task_id', 'project_id']) as $p) {
                $projectOf[trim((string) $p->task_id)] ??= trim((string) $p->project_id);
            }
        }
        foreach ($rows as $r) {
            $r->project_id = $projectOf[trim((string) $r->root_id)] ?? null;
        }

        $roles = $this->projects->rolesFor($context, array_values(array_unique(array_filter(array_map(fn (object $r): ?string => $r->project_id === null ? null : trim((string) $r->project_id), $rows)))));
        $out = [];
        foreach ($rows as $r) {
            $pid = $r->project_id === null ? null : trim((string) $r->project_id);
            $role = $pid !== null ? ($roles[$pid] ?? null) : ($r->created_by === $context->sub ? ProjectRole::Editor : null);
            $due = substr((string) $r->due_day, 0, 10);
            $startOn = $r->start_on === null ? null : substr((string) $r->start_on, 0, 10);
            $id = trim((string) $r->id);
            $out[$id] = [
                'id' => $id,
                'title' => (string) $r->title,
                'assignee_sub' => (string) $r->assignee_sub,
                // The people of this view it counts for (every assignee, ADR-0027).
                'assignees' => array_values(array_map('strval', (array) json_decode((string) $r->shown, true))),
                'project_id' => $pid,
                'start_on' => $startOn,
                'due_on' => $r->due_on === null ? null : substr((string) $r->due_on, 0, 10),
                'due_at' => $r->due_at === null ? null : CarbonImmutable::parse((string) $r->due_at)->utc()->toIso8601ZuluString(),
                'estimate_minutes' => $r->estimate_minutes === null ? null : (int) $r->estimate_minutes,
                'version' => (int) $r->version,
                'can_edit' => $role?->canEditTasks() ?? false,
                'start' => $startOn !== null && $startOn <= $due ? $startOn : $due,
                'due' => $due,
            ];
        }

        return $out;
    }

    /**
     * The root tasks whose work the viewer may see (TaskAccess's rule, ADR-0003): those placed in a
     * project they can see — the one asked for, or any — and, for the workspace, their own private
     * tasks (no project; created by or assigned to them).
     *
     * @return list<string>
     */
    private function roots(WorkspaceContext $context, ?string $projectId): array
    {
        if ($projectId !== null) {
            $projects = [$projectId]; // its visibility was checked by the caller
        } else {
            [$sql, $bindings] = $this->projects->visibleSql($context, 'p');
            $projects = array_map(fn (object $r): string => trim((string) $r->id), $this->db->select(
                "select p.id from projects p where p.workspace_id = ? and {$sql}", [$context->workspaceId, ...$bindings],
            ));
        }
        $roots = $projects === [] ? [] : $this->db->table('project_tasks')->whereIn('project_id', $projects)->pluck('task_id')
            ->map(fn ($id): string => trim((string) $id))->all();
        if ($projectId === null) {
            $mine = $this->db->table('tasks')->whereNull('parent_id')->whereNull('deleted_at')
                ->where(fn ($q) => $q->where('created_by', $context->sub)
                    ->orWhereExists(fn ($a) => $a->selectRaw('1')->from('task_assignees as ta')->whereColumn('ta.task_id', 'tasks.id')->where('ta.sub', $context->sub)))
                ->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
            $placed = [];
            foreach (array_chunk($mine, 1000) as $chunk) {
                foreach ($this->db->table('project_tasks')->whereIn('task_id', $chunk)->pluck('task_id') as $id) {
                    $placed[trim((string) $id)] = true;
                }
            }
            $roots = [...$roots, ...array_values(array_filter($mine, fn (string $id): bool => ! isset($placed[$id])))];
        }

        return array_values(array_unique($roots));
    }

    /** @param  list<string>  $values */
    private static function pgArray(array $values, bool $quote = false): string
    {
        return '{'.implode(',', $quote ? array_map(fn (string $v): string => '"'.addcslashes($v, '"\\').'"', $values) : $values).'}';
    }

    /**
     * @param  list<string>  $subs
     * @return array<string, int>
     */
    private function capacityOf(array $subs): array
    {
        if ($subs === []) {
            return [];
        }

        return $this->db->table('member_capacity')->whereIn('sub', $subs)->pluck('hours_per_week', 'sub')
            ->mapWithKeys(fn ($h, $s): array => [(string) $s => (int) $h])->all();
    }

    /**
     * @param  list<string>  $subs
     * @return array<string, int> working-day masks of those with a saved row (others: Monday–Friday)
     */
    private function workingDaysOf(array $subs): array
    {
        if ($subs === []) {
            return [];
        }

        return $this->db->table('member_capacity')->whereIn('sub', $subs)->pluck('working_days', 'sub')
            ->mapWithKeys(fn ($m, $s): array => [(string) $s => (int) $m])->all();
    }

    /**
     * M6.13 (H54 (3)): the weekly task limits of those who set one (others: none — no count-mode signal).
     *
     * @param  list<string>  $subs
     * @return array<string, int>
     */
    private function taskLimitsOf(array $subs): array
    {
        if ($subs === []) {
            return [];
        }

        return $this->db->table('member_capacity')->whereIn('sub', $subs)->whereNotNull('task_limit')->pluck('task_limit', 'sub')
            ->mapWithKeys(fn ($l, $s): array => [(string) $s => (int) $l])->all();
    }

    /**
     * The working days of the week starting $weekStart, and how many of them the person is away.
     *
     * @param  array{starts_on: string, ends_on: string}|null  $away
     * @return array{0: int, 1: int}
     */
    private function workingDays(DateTimeImmutable $weekStart, ?array $away, int $mask = self::DEFAULT_DAYS): array
    {
        $working = 0;
        $off = 0;
        for ($d = 0; $d < 7; $d++) {
            $day = $weekStart->modify("+{$d} days");
            if (! self::works($mask, $day)) {
                continue;
            }
            $working++;
            $date = $day->format('Y-m-d');
            if ($away !== null && $away['starts_on'] <= $date && $date <= $away['ends_on']) {
                $off++;
            }
        }

        return [$working, $off];
    }

    /**
     * The share of a task's load per week index (only weeks inside the range).
     *
     * @return array<int, float>
     */
    public function spread(string $from, string $due, DateTimeImmutable $rangeStart, int $weeks, int $mask = self::DEFAULT_DAYS): array
    {
        $zone = $rangeStart->getTimezone();
        $day = new DateTimeImmutable($from, $zone);
        $end = new DateTimeImmutable($due, $zone);
        $days = [];
        // Long ranges: at most a year of days is walked (anything longer still spreads evenly).
        for ($i = 0; $day <= $end && $i < 366; $i++, $day = $day->modify('+1 day')) {
            if (self::works($mask, $day)) {
                $days[] = $day;
            }
        }
        if ($days === []) {
            $days = [$end];
        }
        $share = 1 / count($days);
        $out = [];
        foreach ($days as $d) {
            $index = intdiv((int) $rangeStart->diff($d)->format('%r%a'), 7);
            if ((int) $rangeStart->diff($d)->format('%r%a') < 0 || $index >= $weeks) {
                continue;
            }
            $out[$index] = ($out[$index] ?? 0) + $share;
        }

        return $out;
    }
}

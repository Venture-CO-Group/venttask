<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Tasks\Domain\Ics;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Application\Queries\AsPerson;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.8 I1 (spec 23.8, Figma 136:17085 dev note 1): a personal calendar feed, found by its secret
 * token, as an iCalendar document. Only the tasks assigned to the feed's owner that they can see now
 * (TaskAccess in each workspace they belong to, rule 2; RLS: their workspaces only, rule 1), open and
 * with a due date — optionally only those in the chosen projects. By default the title, the dates,
 * the project's name (when they see that project) and a link; the description (its plain text) only
 * when they opted in. An all-day due date is a DATE (VALUE=DATE); a timed one is a UTC moment; a start
 * day makes the event a range (DTSTART / DTEND — the start day begins at midnight in their time zone
 * when the due is timed).
 */
final class CalendarFeed
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AsPerson $asPerson,
        private readonly MyWorkspaces $workspaces,
        private readonly TaskAccess $access,
        private readonly MyDay $myDay,
        private readonly UserClock $clock,
    ) {}

    /** The live feed of this token (a revoked one, a bad shape or an erased account: null — one 404). */
    public function resolve(string $token): ?object
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            return null;
        }

        return $this->db->table('calendar_feeds as f')->join('user_profiles as p', 'p.sub', '=', 'f.sub')
            ->where('f.token_hash', hash('sha256', $token))->whereNull('f.revoked_at')->whereNull('p.erased_at')
            ->first(['f.id', 'f.sub', 'f.project_ids', 'f.include_description', 'f.last_fetched_at']);
    }

    /** M6.10 (Figma 161:26408 "On · 34 tasks"): how many tasks the feed carries now. */
    public function count(object $feed): int
    {
        return count($this->events((string) $feed->sub, (array) json_decode((string) $feed->project_ids, true), false));
    }

    /** The calendar (CRLF lines, RFC 5545). */
    public function render(object $feed): string
    {
        $sub = (string) $feed->sub;
        $ics = (new Ics)
            ->line('BEGIN', 'VCALENDAR')
            ->line('VERSION', '2.0')
            ->line('PRODID', '-//Venture Co//ventTask//EN')
            ->line('CALSCALE', 'GREGORIAN')
            ->line('METHOD', 'PUBLISH')
            ->text('X-WR-CALNAME', 'ventTask')
            ->line('REFRESH-INTERVAL;VALUE=DURATION', 'PT15M')
            ->line('X-PUBLISHED-TTL', 'PT15M');

        foreach ($this->events($sub, (array) json_decode((string) $feed->project_ids, true), (bool) $feed->include_description) as $event) {
            $ics->line('BEGIN', 'VEVENT')->line('UID', $event['id'].'@task.ventureco.app');
            $ics->utc('DTSTAMP', $event['updated_at'])->utc('LAST-MODIFIED', $event['updated_at'])->line('SEQUENCE', (string) $event['version']);
            $ics->text('SUMMARY', $event['title']);
            foreach ($event['dates'] as [$name, $kind, $value]) {
                $kind === 'date' ? $ics->date($name, $value) : $ics->utc($name, $value);
            }
            $ics->text('DESCRIPTION', implode("\n", array_filter([$event['project'], $event['url'], $event['description']], fn (?string $line): bool => $line !== null && $line !== '')));
            if ($event['project'] !== null) {
                $ics->text('CATEGORIES', $event['project']);
            }
            $ics->line('URL', $event['url'])->line('TRANSP', 'TRANSPARENT')->line('END', 'VEVENT');
        }

        return $ics->line('END', 'VCALENDAR')->render();
    }

    /** Calendar clients poll every few minutes: the fetch time is written at most every five. */
    public function touch(object $feed): void
    {
        if ($feed->last_fetched_at === null || new DateTimeImmutable((string) $feed->last_fetched_at) < new DateTimeImmutable('-5 minutes')) {
            $this->db->table('calendar_feeds')->where('id', $feed->id)->update(['last_fetched_at' => now()]);
        }
    }

    /**
     * @param  array<mixed>  $projectIds
     * @return list<array{id: string, title: string, version: int, updated_at: DateTimeImmutable, dates: list<array{0: string, 1: string, 2: mixed}>, project: string|null, url: string, description: string|null}>
     */
    private function events(string $sub, array $projectIds, bool $withDescription): array
    {
        $projectIds = array_values(array_filter($projectIds, fn ($id): bool => is_string($id) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) === 1));

        return $this->asPerson->run($sub, function () use ($sub, $projectIds, $withDescription): array {
            $memberships = $this->workspaces->handle($sub);
            if ($memberships === []) {
                return [];
            }
            $clauses = [];
            $bindings = [];
            $contexts = [];
            foreach ($memberships as $m) {
                $contexts[$m['id']] = WorkspaceContext::scoped($sub, $m['id'], $m['role']);
                [$sql, $b] = $this->access->visibleSql($contexts[$m['id']], 'tasks');
                $clauses[] = "(tasks.workspace_id = ? and {$sql})";
                $bindings = [...$bindings, $m['id'], ...$b];
            }
            $zone = $this->clock->timeZone($sub);

            $rows = Task::query()->withoutGlobalScope('visible')
                // ADR-0027: assigned to me as any of its assignees.
                ->whereExists(fn ($a) => $a->selectRaw('1')->from('task_assignees as ta')->whereColumn('ta.task_id', 'tasks.id')->where('ta.sub', $sub))
                ->whereNull('tasks.completed_at')
                ->where(fn ($q) => $q->whereNotNull('tasks.due_on')->orWhereNotNull('tasks.due_at'))
                ->whereRaw('('.implode(' or ', $clauses).')', $bindings)
                ->when($projectIds !== [], fn ($q) => $q->whereRaw(
                    'exists (select 1 from project_tasks fpt where fpt.task_id = tasks.root_id and fpt.project_id = any(?::char(26)[]))',
                    ['{'.implode(',', $projectIds).'}'],
                ))
                ->orderByRaw('coalesce(tasks.due_on, (tasks.due_at at time zone ?)::date) asc', [$zone->getName()])
                ->orderBy('tasks.id')
                ->limit((int) config('venttask.integrations.ics_max_events'))
                ->get();
            $chips = $this->myDay->projectChips($rows->all(), $contexts);
            $slugs = array_column($memberships, 'slug', 'id');
            $base = rtrim((string) config('app.url'), '/');

            $events = [];
            foreach ($rows as $task) {
                $events[] = [
                    'id' => $task->id,
                    'title' => (string) $task->title,
                    'version' => (int) $task->version,
                    'updated_at' => DateTimeImmutable::createFromInterface($task->updated_at ?? $task->created_at),
                    'dates' => self::dates($task, $zone),
                    'project' => isset($chips[$task->id]) ? (string) $chips[$task->id]['name'] : null,
                    'url' => $base.'/w/'.($slugs[$task->workspace_id] ?? '').'?task='.$task->id,
                    'description' => $withDescription ? (string) ($task->description_text ?? '') : null,
                ];
            }

            return $events;
        });
    }

    /** @return list<array{0: string, 1: string, 2: mixed}> property, 'date' | 'utc', value */
    private static function dates(Task $task, DateTimeZone $zone): array
    {
        $start = $task->start_on?->format('Y-m-d');
        if ($task->due_on !== null) {
            $due = $task->due_on->format('Y-m-d');
            $end = (new DateTimeImmutable($due, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');

            // DTEND of an all-day event is exclusive (the day after the last one).
            return [['DTSTART', 'date', $start ?? $due], ['DTEND', 'date', $end]];
        }
        $at = DateTimeImmutable::createFromInterface($task->due_at);
        if ($start !== null) {
            $from = new DateTimeImmutable($start.' 00:00:00', $zone);
            if ($from < $at) {
                return [['DTSTART', 'utc', $from], ['DTEND', 'utc', $at]];
            }
        }

        // A deadline is a moment: DTSTART alone is a zero-length event (RFC 5545 3.6.1).
        return [['DTSTART', 'utc', $at]];
    }
}

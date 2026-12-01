<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Application\Queries\Dashboard;
use App\Modules\Tasks\Application\Queries\TaskTime;
use App\Modules\Tasks\Application\Queries\UserClock;
use App\Modules\Tasks\Domain\TimeRules;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * M6.4 T5 (spec 23.4, Figma 142:21718 + dev notes): time on a task — the stopwatch and manual entries.
 *
 * - Logging is working on the task: whoever may comment on it (commenter and up; a viewer 403, a
 *   task one cannot see 404). Each entry is its author's: only they edit or delete it (Undo, rule 4).
 * - One running timer per person across every workspace (time_entries_one_running). Starting one on
 *   another task here stops the first; one running in another workspace refuses the start with
 *   "a timer is running elsewhere" — never which task or where.
 * - The day of an entry is the author's own calendar day (UserClock), minutes are whole minutes.
 * - M6.10 (Figma 155:25884, dev notes 155:26242): never on a future day (422 future_date); a
 *   workspace owner or admin edits anyone's entry (audited as such) — deleting stays the author's;
 *   a finished Pomodoro round is an entry with source "pomodoro"; "Stop it & start here" switches
 *   the timer from another workspace in one step, with an Undo.
 */
final class TrackTime implements Undoable
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
        private readonly UserClock $clock,
        private readonly TaskTime $time,
        private readonly Dashboard $dashboard,
        private readonly AsMember $asMember,
    ) {}

    /** @return array<string, mixed> the running entry (TaskTime::entryView) */
    public function start(WorkspaceContext $context, string $taskId): array
    {
        return $this->writes->db->transaction(function () use ($context, $taskId): array {
            $this->mayLog($context, $taskId);
            $running = $this->writes->db->table('time_entries')->where('sub', $context->sub)->where('source', 'timer')->whereNull('ended_at')->lockForUpdate()->first();
            if ($running !== null && trim((string) $running->task_id) === $taskId) {
                return $this->time->entryView($context, (string) $running->id); // already running here: nothing to do
            }
            if ($running !== null) {
                $this->close($context, $running, CarbonImmutable::now()); // dev note 2: starting another stops the first
            }
            $now = CarbonImmutable::now();
            $id = (string) Str::ulid();
            try {
                // A savepoint: a collision with a timer elsewhere must not poison the outer transaction.
                $this->writes->db->transaction(fn () => $this->writes->db->table('time_entries')->insert([
                    'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'sub' => $context->sub, 'source' => 'timer',
                    'spent_on' => $now->setTimezone($this->clock->timeZone($context->sub))->format('Y-m-d'),
                    'started_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]));
            } catch (UniqueConstraintViolationException) {
                throw TimeRules::runningElsewhere();
            }
            $this->audit->record('time.started', $context->workspaceId, 'task', $taskId, null, ['entry_id' => $id], $context->sub);

            return $this->time->entryView($context, $id);
        });
    }

    /**
     * Stops the person's timer wherever it runs (the topbar's ■, the conflict's "stop it"): in the
     * workspace's own scope as its member, so it is audited there. A timer left in a workspace the
     * person has since left is closed by the owner-role lookup (it would block every start).
     *
     * @return array{stopped: bool, workspace_id: string|null, task_id: string|null, minutes: int|null}
     */
    public function stopMine(string $sub): array
    {
        $where = $this->writes->db->selectOne('select * from venttask_running_timer(?)', [$sub]);
        if ($where === null) {
            return ['stopped' => false, 'workspace_id' => null, 'task_id' => null, 'minutes' => null];
        }
        $workspaceId = trim((string) $where->workspace_id);
        $minutes = $this->asMember->run($sub, $workspaceId, fn (WorkspaceContext $context): ?int => $this->writes->db->transaction(function () use ($context): ?int {
            $running = $this->writes->db->table('time_entries')->where('sub', $context->sub)->where('source', 'timer')->whereNull('ended_at')->lockForUpdate()->first();

            return $running === null ? null : $this->close($context, $running, CarbonImmutable::now());
        }));
        if ($minutes === null) {
            $orphan = $this->writes->db->selectOne('select venttask_end_orphan_timer(?, ?) as id', [$sub, CarbonImmutable::now()->toIso8601ZuluString()]);
            Log::info('time.orphan_timer_stopped', ['entry_id' => $orphan?->id]);

            return ['stopped' => $orphan?->id !== null, 'workspace_id' => null, 'task_id' => null, 'minutes' => null];
        }

        return ['stopped' => true, 'workspace_id' => $workspaceId, 'task_id' => trim((string) $where->task_id), 'minutes' => $minutes];
    }

    /**
     * A manual entry: `minutes` on `spent_on` (default: today for the author), or `started_at` –
     * `ended_at` (the day is the start's, in the author's zone, unless given).
     *
     * @param  array{minutes?: int|null, spent_on?: string|null, started_at?: DateTimeInterface|null, ended_at?: DateTimeInterface|null, note?: string|null, source?: string}  $data
     * @return array<string, mixed>
     */
    public function log(WorkspaceContext $context, string $taskId, array $data): array
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $data): array {
            $this->mayLog($context, $taskId);
            $now = CarbonImmutable::now();
            $id = (string) Str::ulid();
            $this->writes->db->table('time_entries')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'sub' => $context->sub, 'source' => ($data['source'] ?? 'manual') === 'pomodoro' ? 'pomodoro' : 'manual',
                ...$this->amount($context, $data, null), 'note' => self::note($data['note'] ?? null), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $row = $this->writes->db->table('time_entries')->where('id', $id)->first();
            $this->audit->record('time.logged', $context->workspaceId, 'task', $taskId, null, ['entry_id' => $id, 'minutes' => (int) $row?->minutes], $context->sub);
            $this->dashboard->invalidate((string) $context->workspaceId);

            return $this->time->entryView($context, $id);
        });
    }

    /**
     * The author's own entry — or, for a workspace owner or admin, anyone's (audited as theirs): its
     * amount (not while the timer runs), day or note.
     *
     * @param  array{minutes?: int|null, spent_on?: string|null, started_at?: DateTimeInterface|null, ended_at?: DateTimeInterface|null, note?: string|null, source?: string}  $data
     * @return array<string, mixed>
     */
    public function update(WorkspaceContext $context, string $taskId, string $entryId, array $data): array
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $entryId, $data): array {
            $row = $this->own($context, $taskId, $entryId, adminMay: true);
            $byAdmin = (string) $row->sub !== $context->sub;
            $running = $row->source === 'timer' && $row->ended_at === null;
            $amount = array_intersect_key($data, array_flip(['minutes', 'started_at', 'ended_at', 'spent_on']));
            if ($running && $amount !== []) {
                throw TimeRules::stillRunning();
            }
            $set = ['updated_at' => CarbonImmutable::now()];
            if ($amount !== []) {
                // A stopped timer's amount typed in by hand is a manual entry from now on.
                $set += $this->amount($context, $amount, $row, (string) $row->sub) + ['source' => $row->source === 'import' ? 'import' : 'manual'];
            }
            if (array_key_exists('note', $data)) {
                $set['note'] = self::note($data['note']);
            }
            $this->writes->db->table('time_entries')->where('id', $entryId)->update($set);
            $this->audit->record('time.edited', $context->workspaceId, 'task', $taskId, ['entry_id' => $entryId, 'minutes' => $row->minutes === null ? null : (int) $row->minutes], ['entry_id' => $entryId, 'minutes' => isset($set['minutes']) ? (int) $set['minutes'] : ($row->minutes === null ? null : (int) $row->minutes), ...($byAdmin ? ['by_admin' => true, 'author' => (string) $row->sub] : [])], $context->sub);
            $this->dashboard->invalidate((string) $context->workspaceId);

            return $this->time->entryView($context, $entryId);
        });
    }

    /** The author's own entry goes (a running timer is discarded); Undo brings it back (rule 4). */
    public function delete(WorkspaceContext $context, string $taskId, string $entryId): IssuedUndo
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $entryId): IssuedUndo {
            $row = $this->own($context, $taskId, $entryId);
            $this->writes->db->table('time_entries')->where('id', $entryId)->delete();
            $this->audit->record('time.deleted', $context->workspaceId, 'task', $taskId, ['entry_id' => $entryId, 'minutes' => $row->minutes === null ? null : (int) $row->minutes], null, $context->sub);
            $this->dashboard->invalidate((string) $context->workspaceId);

            return $this->undo->issue(self::class, ['row' => (array) $row, 'deleted_at' => CarbonImmutable::now()->toIso8601ZuluString()]);
        });
    }

    /** The Undo of delete: the entry back as it was — a timer that ran is back stopped if another runs now. */
    public function undo(array $payload, WorkspaceContext $context): void
    {
        /** @var array<string, mixed> $row */
        $row = $payload['row'];
        if ((string) $row['sub'] !== $context->sub) {
            throw new ResourceNotFound;
        }
        $taskId = trim((string) $row['task_id']);
        $this->mayLog($context, $taskId);
        $row = [...$row, 'id' => trim((string) $row['id']), 'task_id' => $taskId, 'workspace_id' => $context->workspaceId];
        try {
            $this->writes->db->transaction(fn () => $this->writes->db->table('time_entries')->insertOrIgnore($row));
        } catch (UniqueConstraintViolationException) {
            $end = CarbonImmutable::parse((string) $payload['deleted_at']);
            $this->writes->db->table('time_entries')->insertOrIgnore([...$row, 'ended_at' => $end, 'minutes' => self::minutesBetween(CarbonImmutable::parse((string) $row['started_at']), $end)]);
        }
        $this->audit->record('time.restored', $context->workspaceId, 'task', $taskId, null, ['entry_id' => $row['id']], $context->sub);
        $this->dashboard->invalidate((string) $context->workspaceId);
    }

    /** Owners and admins of the workspace edit anyone's entry (dev note 1 of 155:26242). */
    public static function isWorkspaceAdmin(WorkspaceContext $context): bool
    {
        return in_array($context->role, ['owner', 'admin'], true);
    }

    /** Whole minutes between two moments, at least one (a timer that ran is never "no time"). */
    public static function minutesBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return min(100000, max(1, (int) round(max(0, $to->getTimestamp() - $from->getTimestamp()) / 60)));
    }

    /** Stops a running row of this person (locked by the caller); returns its minutes. */
    private function close(WorkspaceContext $context, object $running, CarbonImmutable $at): int
    {
        $minutes = self::minutesBetween(CarbonImmutable::parse((string) $running->started_at), $at);
        $this->writes->db->table('time_entries')->where('id', $running->id)->update(['ended_at' => $at, 'minutes' => $minutes, 'updated_at' => $at]);
        $this->audit->record('time.stopped', $context->workspaceId, 'task', trim((string) $running->task_id), null, ['entry_id' => trim((string) $running->id), 'minutes' => $minutes], $context->sub);
        $this->dashboard->invalidate((string) $context->workspaceId);

        return $minutes;
    }

    /**
     * Whether this person may log time on the task (commenter and up, not in the trash) — 404 / 403
     * otherwise. Closing review I2: "Stop it & start here" asks this first, before it stops anything.
     */
    public function assertMayLog(WorkspaceContext $context, string $taskId): void
    {
        $this->mayLog($context, $taskId);
    }

    private function mayLog(WorkspaceContext $context, string $taskId): ProjectRole
    {
        $role = $this->writes->access->roleForId($context, $taskId) ?? throw new ResourceNotFound;
        if (! $role->canComment()) {
            throw new Forbidden;
        }
        if (! $this->writes->db->table('tasks')->where('id', $taskId)->whereNull('deleted_at')->exists()) {
            throw new ResourceNotFound; // a task in the trash takes no time
        }

        return $role;
    }

    /** The author's entry on this visible task; someone else's is 403 (it is there), none at all 404. */
    private function own(WorkspaceContext $context, string $taskId, string $entryId, bool $adminMay = false): object
    {
        if ($this->writes->access->roleForId($context, $taskId) === null) {
            throw new ResourceNotFound;
        }
        $row = $this->writes->db->table('time_entries')->where('id', $entryId)->where('task_id', $taskId)->lockForUpdate()->first() ?? throw new ResourceNotFound;
        if ((string) $row->sub !== $context->sub && ! ($adminMay && self::isWorkspaceAdmin($context))) {
            throw new Forbidden;
        }

        return $row;
    }

    /**
     * @param  array{minutes?: int|null, spent_on?: string|null, started_at?: DateTimeInterface|null, ended_at?: DateTimeInterface|null}  $data
     * @return array{spent_on: string, started_at: CarbonImmutable|null, ended_at: CarbonImmutable|null, minutes: int}
     */
    private function amount(WorkspaceContext $context, array $data, ?object $before, ?string $author = null): array
    {
        $zone = $this->clock->timeZone($author ?? $context->sub);
        $from = isset($data['started_at']) ? CarbonImmutable::instance($data['started_at'])->utc() : null;
        $to = isset($data['ended_at']) ? CarbonImmutable::instance($data['ended_at'])->utc() : null;
        if ($from !== null && $to !== null) {
            if ($to->lessThanOrEqualTo($from)) {
                throw TimeRules::badRange();
            }
            $minutes = self::minutesBetween($from, $to);
            $day = $data['spent_on'] ?? $from->setTimezone($zone)->format('Y-m-d');
        } else {
            $minutes = (int) ($data['minutes'] ?? ($before === null ? 0 : $before->minutes));
            $from = $to = null;
            $day = $data['spent_on'] ?? ($before === null ? CarbonImmutable::now($zone)->format('Y-m-d') : substr((string) $before->spent_on, 0, 10));
        }
        if ($minutes < 1) {
            throw TimeRules::badRange();
        }
        if ($minutes > TimeRules::MAX_MANUAL_MINUTES) {
            throw TimeRules::tooLong();
        }
        $now = CarbonImmutable::now();
        $today = $now->setTimezone($zone)->format('Y-m-d');
        if ((string) $day > $today || ($from !== null && $from->setTimezone($zone)->format('Y-m-d') > $today)) {
            throw TimeRules::futureDate();
        }

        return ['spent_on' => (string) $day, 'started_at' => $from, 'ended_at' => $to, 'minutes' => $minutes];
    }

    /** Plain text, one line of at most 500 characters; an empty note is none. */
    private static function note(mixed $note): ?string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $note));

        return $text === '' ? null : mb_substr($text, 0, 500);
    }
}

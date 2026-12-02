<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Application\Actions;

use App\Modules\Platform\Domain\Events\OutboxRecorded;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Realtime\Application\Jobs\RevokeLostCrdtAccess;
use App\Modules\Realtime\Application\Queries\CrdtSubjects;
use App\Modules\Realtime\Domain\Contracts\PresenceDirectory;
use App\Modules\Realtime\Infrastructure\CrdtSignal;
use App\Modules\Tasks\Application\Queries\TaskIds;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\Events\MemberRoleChanged;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * M7.11 (ADR-0024 follow-up, ADR-0012 M3.1): when someone may have lost access to a description
 * edited together, the subjects someone opened together (crdt_subjects rows) are checked again off
 * the request, after the commit (RevokeLostCrdtAccess):
 * - a known person (removed from the workspace, demoted, taken off a task): their access is checked
 *   again (CrdtSubjects — the rule of every request and channel join); where it is gone and they are
 *   on the subject's presence channel, `crdt.revoked` with their sub goes there — their client closes,
 *   the others (who already see them in the row) drop them. Where they are not present, nothing is
 *   said; where presence is not known, `crdt.access` (no sub) — so a sub is never told to anyone
 *   who did not already see it.
 * - not known who (a project's visibility changed or a member was removed from it, a task left a
 *   project or was deleted): `crdt.access` on the subjects concerned (the task and everything under
 *   it) — each client pulls, a 404 closes it.
 * Only ids and numbers travel. The API refuses whoever lost access in any case (404 / 403).
 */
final class RevokeCrdtAccess
{
    private const ACTOR = 'system:realtime';

    /** At most this many subjects per check (the most recently active). */
    private const MAX_SUBJECTS = 500;

    /** Workspace roles, strongest first: only a step down can take something away. */
    private const RANK = ['owner' => 4, 'admin' => 3, 'member' => 2, 'guest' => 1];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly AsMember $member,
        private readonly CrdtSubjects $subjects,
        private readonly TaskIds $tasks,
        private readonly PresenceDirectory $presence,
    ) {}

    public function memberLeft(MemberLeft $event): void
    {
        $this->queue($event->workspaceId, 'workspace', $event->workspaceId, [$event->sub]);
    }

    public function roleChanged(MemberRoleChanged $event): void
    {
        if ((self::RANK[$event->to] ?? 0) >= (self::RANK[$event->from] ?? 0)) {
            return; // a promotion takes nothing away
        }
        $this->queue($event->workspaceId, 'workspace', $event->workspaceId, [$event->sub]);
    }

    public function handle(OutboxRecorded $recorded): void
    {
        $event = $recorded->event;
        if ($event instanceof ProjectChanged) {
            if ($event->kind === 'deleted') {
                // A deleted project's tasks went to the trash with it: look at every subject.
                $this->queue($event->workspaceId, 'workspace', $event->workspaceId, null);
            } elseif (($event->kind === 'updated' && in_array('visibility', $event->fields, true))
                || ($event->kind === 'members' && in_array('member_removed', $event->fields, true))) {
                $this->queue($event->workspaceId, 'project', $event->projectId, null);
            }
        } elseif ($event instanceof TaskChanged && ($event->formerProjectIds !== [] || $event->formerSubs !== [] || $event->kind === 'deleted')) {
            // Out of a project (or deleted): anyone may have lost it; only taken off someone: only them.
            $everyone = $event->formerProjectIds !== [] || $event->kind === 'deleted';
            $this->queue($event->workspaceId, 'task', $event->taskId, $everyone ? null : array_values($event->formerSubs));
        }
    }

    /** @param  list<string>|null  $subs  null: who may have lost it is not known — everyone checks (crdt.access) */
    public function check(string $workspaceId, string $scope, string $scopeId, ?array $subs): void
    {
        if (! CrdtSubjects::enabled('task_description')) {
            return;
        }
        $system = WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner');
        $rows = $this->scope->run($system, fn (): array => $this->rows($scope, $scopeId));
        if ($rows === []) {
            return;
        }
        if ($subs === null) {
            foreach ($rows as $row) {
                $this->signal('crdt.access', $workspaceId, $row);
            }

            return;
        }
        foreach (array_values(array_unique($subs)) as $sub) {
            // null from AsMember: not a member any more — every subject of the workspace is gone for them.
            $lost = $this->member->run($sub, $workspaceId, fn (WorkspaceContext $context): array => array_values(array_filter(
                $rows,
                fn (object $row): bool => $this->subjects->access($context, (string) $row->subject_type, (string) $row->subject_id) === null,
            ))) ?? $rows;
            foreach ($lost as $row) {
                $present = $this->presence->members(CrdtSignal::channelName($workspaceId, (string) $row->subject_type, (string) $row->subject_id));
                if ($present === null) {
                    $this->signal('crdt.access', $workspaceId, $row);
                } elseif (in_array($sub, $present, true)) {
                    $this->signal('crdt.revoked', $workspaceId, $row, $sub);
                }
            }
        }
    }

    private function signal(string $type, string $workspaceId, object $row, ?string $sub = null): void
    {
        broadcast(new CrdtSignal($type, $workspaceId, (string) $row->subject_type, (string) $row->subject_id, (int) $row->last_seq, (int) $row->epoch, $sub));
    }

    /** @param  list<string>|null  $subs */
    private function queue(string $workspaceId, string $scope, string $scopeId, ?array $subs): void
    {
        if (! CrdtSubjects::enabled('task_description')) {
            return;
        }
        try {
            // After the commit: the worker must see the membership / visibility as it now is.
            RevokeLostCrdtAccess::dispatch($workspaceId, $scope, $scopeId, $subs)->afterCommit();
        } catch (Throwable $e) {
            Log::warning('crdt_revoke_failed', ['event' => 'crdt_revoke_failed', 'workspace_id' => $workspaceId, 'exception' => $e::class]);
        }
    }

    /**
     * The subjects in reach, inside the workspace scope: a task and everything under it, a
     * project's tasks (filtered before the limit), or the workspace's most recently active.
     *
     * @return list<object>
     */
    private function rows(string $scope, string $scopeId): array
    {
        $base = fn () => $this->db->table('crdt_subjects')->where('subject_type', 'task_description')->select(['subject_type', 'subject_id', 'last_seq', 'epoch']);
        if ($scope === 'workspace') {
            return $base()->orderByDesc('updated_at')->limit(self::MAX_SUBJECTS)->get()->all();
        }
        // Through the Tasks module's own queries: which tasks the change reaches.
        $ids = $scope === 'project' ? $this->tasks->inProject($scopeId) : $this->tasks->subtree($scopeId);
        $rows = [];
        foreach (array_chunk($ids, 5000) as $chunk) {
            array_push($rows, ...$base()->whereIn('subject_id', $chunk)->get()->all());
            if (count($rows) >= self::MAX_SUBJECTS) {
                break;
            }
        }

        return array_slice($rows, 0, self::MAX_SUBJECTS);
    }
}

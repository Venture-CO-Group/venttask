<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Application\Actions;

use App\Modules\Platform\Domain\Events\OutboxRecorded;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Realtime\Application\Jobs\RevokeLostCrdtAccess;
use App\Modules\Realtime\Application\Queries\CrdtSubjects;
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
 * edited together — removed from the workspace, their role changed, its project made private or its
 * members changed, the task taken out of a project, off someone, or deleted — every candidate's
 * access is checked again on the server (CrdtSubjects: the same rule as every request and channel
 * join), and whoever lost it gets `crdt.revoked` with their sub on the subject's channel: their
 * client closes the session, the others drop them from the presence row. When a project or a task
 * changed, who could see it before is not known: `crdt.access` (no sub) makes every client on the
 * channel pull, and the one that gets 404 closes the same way. Only subjects someone
 * opened together (a crdt_subjects row) are looked at. Best effort and off the request: the API
 * refuses whoever lost access in any case (404 / 403).
 */
final class RevokeCrdtAccess
{
    private const ACTOR = 'system:realtime';

    /** At most this many subjects per check (the most recently active). */
    private const MAX_SUBJECTS = 500;

    /** Project changes that can change who sees its tasks. */
    private const PROJECT_KINDS = ['updated', 'members', 'deleted'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly AsMember $member,
        private readonly CrdtSubjects $subjects,
        private readonly TaskIds $tasks,
    ) {}

    public function memberLeft(MemberLeft $event): void
    {
        $this->queue($event->workspaceId, 'workspace', $event->workspaceId, [$event->sub]);
    }

    public function roleChanged(MemberRoleChanged $event): void
    {
        $this->queue($event->workspaceId, 'workspace', $event->workspaceId, [$event->sub]);
    }

    public function handle(OutboxRecorded $recorded): void
    {
        $event = $recorded->event;
        if ($event instanceof ProjectChanged && in_array($event->kind, self::PROJECT_KINDS, true)) {
            // A deleted project's tasks went to the trash with it: look at every subject then.
            $this->queue($event->workspaceId, $event->kind === 'deleted' ? 'workspace' : 'project', $event->kind === 'deleted' ? $event->workspaceId : $event->projectId, null);
        } elseif ($event instanceof TaskChanged && ($event->formerProjectIds !== [] || $event->formerSubs !== [] || $event->kind === 'deleted')) {
            // Out of a project (or deleted): anyone may have lost it; only taken off someone: only them.
            $everyone = $event->formerProjectIds !== [] || $event->kind === 'deleted';
            $this->queue($event->workspaceId, 'task', $event->taskId, $everyone ? null : array_values($event->formerSubs));
        }
    }

    /**
     * @param  list<string>|null  $subs  null: who may have lost it is not known (a project or a task
     *                                   changed): everyone on the channel is asked to check (crdt.access)
     */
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
            // Each client pulls; whoever gets 404 closes. Names nobody.
            foreach ($rows as $row) {
                broadcast(new CrdtSignal('crdt.access', $workspaceId, (string) $row->subject_type, (string) $row->subject_id, (int) $row->last_seq, (int) $row->epoch));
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
                broadcast(new CrdtSignal('crdt.revoked', $workspaceId, (string) $row->subject_type, (string) $row->subject_id, (int) $row->last_seq, (int) $row->epoch, $sub));
            }
        }
    }

    /** @param  list<string>|null  $subs */
    private function queue(string $workspaceId, string $scope, string $scopeId, ?array $subs): void
    {
        if (! CrdtSubjects::enabled('task_description')) {
            return;
        }
        try {
            RevokeLostCrdtAccess::dispatch($workspaceId, $scope, $scopeId, $subs);
        } catch (Throwable $e) {
            Log::warning('crdt_revoke_failed', ['event' => 'crdt_revoke_failed', 'workspace_id' => $workspaceId, 'exception' => $e::class]);
        }
    }

    /**
     * The subjects in reach, inside the workspace scope.
     *
     * @return list<object>
     */
    private function rows(string $scope, string $scopeId): array
    {
        $query = $this->db->table('crdt_subjects')->where('subject_type', 'task_description')
            ->orderByDesc('updated_at')->limit(self::MAX_SUBJECTS);
        if ($scope === 'task') {
            $query->where('subject_id', $scopeId);
        }
        $rows = $query->get(['subject_type', 'subject_id', 'last_seq', 'epoch'])->all();
        if ($scope === 'project' && $rows !== []) {
            // Through the Tasks module's own query: which of them sit in the project.
            $inProject = array_flip($this->tasks->inProject($scopeId));
            $rows = array_values(array_filter($rows, fn (object $row): bool => isset($inProject[trim((string) $row->subject_id)])));
        }

        return array_values($rows);
    }
}

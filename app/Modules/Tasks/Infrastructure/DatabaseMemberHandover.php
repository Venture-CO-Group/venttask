<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Tasks\Application\Actions\TaskAssignees;
use App\Modules\Tasks\Application\Actions\TaskWrites;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\Contracts\MemberHandover;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/** Inside the remover's workspace scope: every handed-over task is audited and told (outbox). */
final class DatabaseMemberHandover implements MemberHandover
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskWrites $writes,
        private readonly TaskAccess $access,
        private readonly MembershipRole $members,
        private readonly TaskAssignees $assignees,
    ) {}

    /** Open tasks the person is one of the assignees of (ADR-0027). */
    public function openAssigned(string $sub): int
    {
        return $this->openOf($sub)->count();
    }

    private function openOf(string $sub): Builder
    {
        return $this->db->table('tasks')->whereNull('completed_at')->whereNull('deleted_at')
            ->whereExists(fn ($a) => $a->selectRaw('1')->from('task_assignees as ta')->whereColumn('ta.task_id', 'tasks.id')->where('ta.sub', $sub));
    }

    public function handOver(WorkspaceContext $context, string $fromSub, ?string $toSub): int
    {
        $ids = $this->openOf($fromSub)->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
        // Being the assignee lets one see a task (ADR-0003) — so a task goes only to someone who can
        // see it already. Everything else, e.g. another person's private task that was assigned to
        // the leaver, is left without an assignee: a handover never opens a task to anyone.
        $given = [];
        if ($toSub !== null) {
            $role = $this->members->of($toSub, (string) $context->workspaceId);
            $given = $role === null ? [] : $this->access->visibleIds(WorkspaceContext::scoped($toSub, (string) $context->workspaceId, $role), $ids);
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $lists = [];
            foreach ($this->db->table('task_assignees')->whereIn('task_id', $chunk)->orderBy('task_id')->orderBy('position')->get(['task_id', 'sub']) as $a) {
                $lists[trim((string) $a->task_id)][] = (string) $a->sub;
            }
            foreach ($chunk as $id) {
                $before = $lists[$id] ?? [];
                $to = in_array($id, $given, true) ? $toSub : null;
                // The leaver's place goes to the one chosen (already on it: they just stay); else the
                // leaver is taken off and the next one steps up.
                $after = array_values(array_unique(array_filter(array_map(fn (string $s): ?string => $s === $fromSub ? $to : $s, $before))));
                $this->assignees->putRow((string) $context->workspaceId, $id, $after);
                $this->writes->record($context, 'updated', $id, ['assignee_sub' => $before[0] ?? null, 'assignees' => $before], ['assignee_sub' => $after[0] ?? null, 'assignees' => $after]);
            }
        }
        $this->db->table('task_followers')->where('sub', $fromSub)->delete();
        $this->db->table('my_day_entries')->where('sub', $fromSub)->delete(); // personal rows leave with the person (GDPR)

        return count($given);
    }
}

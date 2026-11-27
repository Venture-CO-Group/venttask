<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Tasks\Application\Actions\TaskWrites;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\Contracts\MemberHandover;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** Inside the remover's workspace scope: every handed-over task is audited and told (outbox). */
final class DatabaseMemberHandover implements MemberHandover
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskWrites $writes,
        private readonly TaskAccess $access,
        private readonly MembershipRole $members,
    ) {}

    public function openAssigned(string $sub): int
    {
        return $this->db->table('tasks')->where('assignee_sub', $sub)->whereNull('completed_at')->whereNull('deleted_at')->count();
    }

    public function handOver(WorkspaceContext $context, string $fromSub, ?string $toSub): int
    {
        $ids = $this->db->table('tasks')->where('assignee_sub', $fromSub)->whereNull('completed_at')->whereNull('deleted_at')
            ->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
        // Being the assignee lets one see a task (ADR-0003) — so a task goes only to someone who can
        // see it already. Everything else, e.g. another person's private task that was assigned to
        // the leaver, is left without an assignee: a handover never opens a task to anyone.
        $given = [];
        if ($toSub !== null) {
            $role = $this->members->of($toSub, (string) $context->workspaceId);
            $given = $role === null ? [] : $this->access->visibleIds(WorkspaceContext::scoped($toSub, (string) $context->workspaceId, $role), $ids);
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($chunk as $id) {
                $to = in_array($id, $given, true) ? $toSub : null;
                $this->db->table('tasks')->where('id', $id)->update(['assignee_sub' => $to, 'version' => $this->db->raw('version + 1'), 'updated_at' => now()]);
                $this->writes->record($context, 'updated', $id, ['assignee_sub' => $fromSub], ['assignee_sub' => $to]);
            }
        }
        $this->db->table('task_followers')->where('sub', $fromSub)->delete();
        $this->db->table('my_day_entries')->where('sub', $fromSub)->delete(); // personal rows leave with the person (GDPR)

        return count($given);
    }
}

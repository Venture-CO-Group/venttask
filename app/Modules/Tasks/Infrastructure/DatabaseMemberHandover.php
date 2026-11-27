<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Tasks\Application\Actions\TaskWrites;
use App\Modules\Tasks\Domain\Contracts\MemberHandover;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** Inside the remover's workspace scope: every handed-over task is audited and told (outbox). */
final class DatabaseMemberHandover implements MemberHandover
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskWrites $writes,
    ) {}

    public function openAssigned(string $sub): int
    {
        return $this->db->table('tasks')->where('assignee_sub', $sub)->whereNull('completed_at')->whereNull('deleted_at')->count();
    }

    public function handOver(WorkspaceContext $context, string $fromSub, ?string $toSub): int
    {
        $ids = $this->db->table('tasks')->where('assignee_sub', $fromSub)->whereNull('completed_at')->whereNull('deleted_at')
            ->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->db->table('tasks')->whereIn('id', $chunk)->update(['assignee_sub' => $toSub, 'version' => $this->db->raw('version + 1'), 'updated_at' => now()]);
            foreach ($chunk as $id) {
                $this->writes->record($context, 'updated', $id, ['assignee_sub' => $fromSub], ['assignee_sub' => $toSub]);
            }
        }
        $this->db->table('task_followers')->where('sub', $fromSub)->delete();

        return count($ids);
    }
}

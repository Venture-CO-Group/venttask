<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseFollowers implements Followers
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function add(WorkspaceContext $context, string $taskId, array $subs): void
    {
        foreach (array_unique(array_filter($subs, fn ($s): bool => is_string($s) && $s !== '' && ! str_starts_with($s, 'system:'))) as $sub) {
            $this->db->statement(
                'insert into task_followers (id, workspace_id, task_id, sub, created_at) values (?, ?, ?, ?, now()) on conflict (task_id, sub) do nothing',
                [(string) Str::ulid(), $context->workspaceId, $taskId, $sub],
            );
        }
    }

    public function remove(WorkspaceContext $context, string $taskId, string $sub): void
    {
        $this->db->table('task_followers')->where('task_id', $taskId)->where('sub', $sub)->delete();
    }

    public function of(string $taskId): array
    {
        return $this->db->table('task_followers')->where('task_id', $taskId)->orderBy('created_at')->pluck('sub')->map(fn ($s): string => (string) $s)->all();
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Actions;

use App\Modules\Collaboration\Application\Queries\DocFacts;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * M6.1 U2 (spec 23.1): "I opened this" — a task or a project of this workspace, for the ⌘K empty
 * state and My Day. Only something I may see right now (404 otherwise, rule 2). One row per item
 * (opening again moves it up); a person keeps at most KEEP rows per workspace. Not audited: a
 * personal trace that changes nobody's data, ids only.
 */
final class RecordRecentItem
{
    public const KEEP = 20;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly ProjectAccess $projects,
        private readonly DocFacts $docs,
    ) {}

    public function handle(WorkspaceContext $context, string $type, string $id): void
    {
        $visible = match ($type) {
            'task' => $this->tasks->visibleIds($context, [$id]) !== [],
            'project' => $this->projects->visibleIds($context, [$id]) !== [],
            'doc' => ($doc = $this->docs->live([$id])[$id] ?? null) !== null && $this->projects->visibleIds($context, [$doc['project_id']]) !== [],
            default => false,
        };
        if (! $visible) {
            throw new ResourceNotFound;
        }

        $this->db->statement(
            'insert into recent_items (id, workspace_id, sub, item_type, item_id, opened_at)
             values (?, ?, ?, ?, ?, ?)
             on conflict (workspace_id, sub, item_type, item_id) do update set opened_at = excluded.opened_at',
            [(string) Str::ulid(), $context->workspaceId, $context->sub, $type, $id, now()->utc()],
        );
        $this->db->delete(
            'delete from recent_items where sub = ? and workspace_id = ? and id not in (
                select id from recent_items where sub = ? and workspace_id = ? order by opened_at desc, id desc limit ?)',
            [$context->sub, $context->workspaceId, $context->sub, $context->workspaceId, self::KEEP],
        );
    }
}

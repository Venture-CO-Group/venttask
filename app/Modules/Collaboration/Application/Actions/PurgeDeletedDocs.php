<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Collaboration\Domain\Events\ProjectDocChanged;
use App\Modules\Files\Domain\Contracts\DocFileBytes;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.13 (owner decision 2026-12-01, H57 7): a project doc deleted more than 30 days ago is removed
 * for good — the page, its subpages, its versions (they go with it: foreign keys on delete cascade).
 * Docs keep no comments or mention rows of their own; the search index forgot the page when it was
 * deleted. A live subpage (put back on its own meanwhile) is lifted to the top level first.
 * One workspace at a time, in its scope.
 *
 * M7.2 (c): the pages' images and attachments go too — their bytes released first (DocFileBytes),
 * their rows with the pages (foreign key, on delete cascade).
 */
final class PurgeDeletedDocs
{
    public const ACTOR = 'system:docs';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly DocFileBytes $files,
    ) {}

    /** @return list<string> workspaces with pages deleted before the cutoff */
    public static function workspacesDue(ConnectionInterface $owner, DateTimeInterface $cutoff): array
    {
        return $owner->table('project_docs')->whereNotNull('deleted_at')->where('deleted_at', '<', $cutoff)
            ->distinct()->pluck('workspace_id')->map(fn ($id): string => (string) $id)->all();
    }

    /** @return int pages removed */
    public function workspace(string $workspaceId, DateTimeInterface $cutoff): int
    {
        return $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner'), fn (): int => $this->db->transaction(function () use ($workspaceId, $cutoff): int {
            $rows = $this->db->table('project_docs')->whereNotNull('deleted_at')->where('deleted_at', '<', $cutoff)->get(['id', 'project_id']);
            if ($rows->isEmpty()) {
                return 0;
            }
            $ids = $rows->pluck('id')->map(fn ($id): string => (string) $id)->all();
            $this->db->table('project_docs')->whereIn('parent_id', $ids)->whereNull('deleted_at')->update(['parent_id' => null]);
            $this->files->releaseDocs($ids);
            $this->db->table('project_doc_versions')->whereIn('doc_id', $ids)->delete();
            $removed = $this->db->table('project_docs')->whereIn('id', $ids)->delete();
            foreach ($rows->groupBy('project_id') as $projectId => $pages) {
                $pageIds = $pages->pluck('id')->map(fn ($id): string => (string) $id)->values()->all();
                $this->audit->record('doc.purged', $workspaceId, 'project', (string) $projectId, null, ['pages' => $pageIds], self::ACTOR);
                $this->outbox->record(new ProjectDocChanged('purged', $workspaceId, (string) $projectId, $pageIds, self::ACTOR));
            }

            return $removed;
        }));
    }
}

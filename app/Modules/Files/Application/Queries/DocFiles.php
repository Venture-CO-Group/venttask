<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Queries;

use App\Modules\Collaboration\Application\Queries\DocFacts;
use App\Modules\Collaboration\Application\Queries\DocPages;
use App\Modules\Files\Domain\ScanStatus;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.2 (c), Figma 167:26654 (image node states, attachment chip): what the files a page refers to
 * are, for whoever reads the page (404 otherwise, rule 2). The page's JSON holds only file ids; a
 * reference resolves only to a file of a doc of the same project. Each id comes back with a state:
 *
 * - uploading — announced, the bytes not yet confirmed;
 * - scanning — arrived, ventSec has not said clean (also when no scanner runs: nothing opens);
 * - clean — preview (an image) and download may be asked for;
 * - infected — blocked, never opens;
 * - removed — taken off (Undo window over or not), or gone with a purged page while this page still refers to it;
 * - unavailable — not a file of this project's docs (another project or workspace, a task's or a
 *   post's file, or nothing at all): nothing else is said about it.
 *
 * Name, type and size only for the first four.
 */
final class DocFiles
{
    public const MAX_IDS = 50;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly DocPages $pages,
        private readonly DocFacts $docs,
    ) {}

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public function resolve(WorkspaceContext $context, string $docId, array $ids): array
    {
        [$page] = $this->pages->visible($context, $docId);
        $projectId = trim((string) $page->project_id);
        $onPage = DocFacts::filesIn((array) json_decode((string) $page->body, true));
        $ids = array_slice(array_values(array_unique(array_filter($ids, fn (string $id): bool => preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) === 1))), 0, self::MAX_IDS);
        $rows = $ids === [] ? collect() : $this->db->table('files')->whereIn('id', $ids)
            ->get(['id', 'doc_id', 'name', 'mime', 'bytes', 'upload_status', 'scan_status', 'thumbnail_key', 'deleted_at'])
            ->keyBy(fn (object $f): string => trim((string) $f->id));
        $projects = [];

        $out = [];
        foreach ($ids as $id) {
            $file = $rows->get($id);
            if ($file === null) {
                // Gone for good (purged with its page) — or never one of this workspace's files.
                $out[] = ['id' => $id, 'state' => in_array($id, $onPage, true) ? 'removed' : 'unavailable'];

                continue;
            }
            $owner = $file->doc_id === null ? null : trim((string) $file->doc_id);
            $project = $owner === null ? null : ($projects[$owner] ??= $this->docs->projectOf($owner));
            if ($project !== $projectId) {
                $out[] = ['id' => $id, 'state' => 'unavailable'];

                continue;
            }
            if ($file->deleted_at !== null) {
                $out[] = ['id' => $id, 'state' => 'removed'];

                continue;
            }
            $status = ScanStatus::from((string) $file->scan_status);
            $state = match (true) {
                $file->upload_status !== 'complete' => 'uploading',
                $status === ScanStatus::Infected => 'infected',
                $status === ScanStatus::Clean => 'clean',
                default => 'scanning',
            };
            $out[] = [
                'id' => $id, 'state' => $state, 'name' => (string) $file->name, 'mime' => (string) $file->mime, 'bytes' => (int) $file->bytes,
                'preview' => $state === 'clean' && $file->thumbnail_key !== null,
            ];
        }

        return $out;
    }
}

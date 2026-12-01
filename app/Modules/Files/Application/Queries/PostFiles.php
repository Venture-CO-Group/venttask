<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Projects\Domain\ProjectRole;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.10 (extra 1, Figma 157:26224): the files of project posts, as the feed shows them (chips).
 * The caller (PostFeed) already checked that the person sees the project (rule 2); only arrived,
 * live files. Download only once clean (rule 9 — TaskFiles::view), remove for the uploader or a
 * project admin.
 */
final class PostFiles
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProfileNames $names,
    ) {}

    /**
     * @param  list<string>  $postIds
     * @return array<string, list<array<string, mixed>>> post id → its files, oldest first
     */
    public function forPosts(array $postIds, string $viewer, ProjectRole $role): array
    {
        if ($postIds === []) {
            return [];
        }
        $rows = $this->db->table('files')->whereIn('post_id', $postIds)->where('upload_status', 'complete')->whereNull('deleted_at')
            ->orderBy('created_at')->orderBy('id')->get();
        $people = $this->names->of($rows->pluck('uploaded_by')->map(fn ($s): string => (string) $s)->unique()->values()->all());
        $out = [];
        foreach ($rows as $f) {
            $mine = (string) $f->uploaded_by === $viewer;
            $out[trim((string) $f->post_id)][] = TaskFiles::view($f, $people[(string) $f->uploaded_by] ?? '', ($mine && $role->canComment()) || $role->canManage());
        }

        return $out;
    }
}

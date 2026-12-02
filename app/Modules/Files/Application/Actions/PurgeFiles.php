<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Actions;

use App\Modules\Files\Domain\Contracts\FileStorage;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;

/**
 * The bytes of files that are gone for good: removed 30 days ago, on a task 30 days in the trash,
 * or an upload abandoned for a day. Runs before the task trash is emptied, so no object is orphaned.
 * Task files and project-post files alike (closing review B2: a post file has no task — the left
 * join keeps it in; a removed post file and an abandoned post upload go like a task's), and the
 * files of a post deleted 30 days ago (its Undo long expired; the post row itself stays).
 */
final class PurgeFiles
{
    public function __construct(private readonly FileStorage $storage) {}

    /** @param  ConnectionInterface  $db  the owner connection (every workspace), or a scoped one */
    public function run(ConnectionInterface $db, DateTimeInterface $cutoff, DateTimeInterface $abandoned): int
    {
        $rows = $db->table('files as f')->leftJoin('tasks as t', 't.id', '=', 'f.task_id')->leftJoin('project_posts as p', 'p.id', '=', 'f.post_id')
            ->where(fn ($q) => $q->where('f.deleted_at', '<', $cutoff)
                ->orWhere('t.deleted_at', '<', $cutoff)
                // Closing re-review: a post is only soft-deleted (its Undo) — 30 days on, its files go.
                ->orWhere('p.deleted_at', '<', $cutoff)
                ->orWhere(fn ($p) => $p->where('f.upload_status', 'pending')->where('f.created_at', '<', $abandoned)))
            ->limit(5000)->get(['f.id', 'f.storage_key', 'f.thumbnail_key']);
        foreach ($rows as $row) {
            foreach (array_filter([(string) $row->storage_key, $row->thumbnail_key === null ? null : (string) $row->thumbnail_key]) as $key) {
                $this->storage->delete($key);
            }
            $db->table('files')->where('id', $row->id)->delete();
        }

        return $rows->count();
    }

    /**
     * M7.2 (c) review (retention): a doc's image or attachment that nothing refers to any more — no
     * page of its project (live or in the doc trash) and none of their kept versions — is removed
     * once it is older than $before (soft: deleted_at, by the system). run() takes its bytes 30
     * days later, like any removed file. A version that still names it keeps it (Restore brings it back).
     *
     * @param  ConnectionInterface  $db  the owner connection (every workspace), or a scoped one
     * @return int files removed
     */
    public function orphanedDocFiles(ConnectionInterface $db, DateTimeInterface $before): int
    {
        return $db->update(
            "update files set deleted_at = now(), deleted_by = 'system:files', updated_at = now()
             where id in (
               select f.id from files f join project_docs d on d.id = f.doc_id
               where f.deleted_at is null and f.upload_status = 'complete' and f.created_at < ?
                 and not exists (select 1 from project_docs p where p.project_id = d.project_id and strpos(p.body::text, f.id::text) > 0)
                 and not exists (select 1 from project_doc_versions v join project_docs pv on pv.id = v.doc_id
                                 where pv.project_id = d.project_id and strpos(v.body::text, f.id::text) > 0)
               limit 5000)",
            [$before],
        );
    }

    /**
     * Final M6 review (S1): a public form's upload that never completed, gone a few minutes after
     * its presigned URL expired (venttask.files.presign_seconds + 5 min) instead of waiting a day.
     *
     * @param  ConnectionInterface  $db  the owner connection (every workspace), or a scoped one
     */
    public function abandonedFormUploads(ConnectionInterface $db, DateTimeInterface $before): int
    {
        $rows = $db->table('files')->where('origin', 'form')->where('upload_status', 'pending')->where('created_at', '<', $before)
            ->orderBy('id')->limit(5000)->get(['id', 'storage_key']);
        $purged = 0;
        foreach ($rows as $row) {
            // Re-review N-1: an upload completed since the read keeps its row and its bytes — the row
            // goes only while still pending, and the bytes only once the row is really gone.
            if ($db->table('files')->where('id', $row->id)->where('upload_status', 'pending')->delete() === 1) {
                $this->storage->delete((string) $row->storage_key);
                $purged++;
            }
        }

        return $purged;
    }
}

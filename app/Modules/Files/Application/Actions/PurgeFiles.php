<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Actions;

use App\Modules\Files\Domain\Contracts\FileStorage;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;

/**
 * The bytes of files that are gone for good: removed 30 days ago, on a task 30 days in the trash,
 * or an upload abandoned for a day. Runs before the task trash is emptied, so no object is orphaned.
 */
final class PurgeFiles
{
    public function __construct(private readonly FileStorage $storage) {}

    /** @param  ConnectionInterface  $db  the owner connection (every workspace), or a scoped one */
    public function run(ConnectionInterface $db, DateTimeInterface $cutoff, DateTimeInterface $abandoned): int
    {
        $rows = $db->table('files as f')->join('tasks as t', 't.id', '=', 'f.task_id')
            ->where(fn ($q) => $q->where('f.deleted_at', '<', $cutoff)
                ->orWhere('t.deleted_at', '<', $cutoff)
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
}

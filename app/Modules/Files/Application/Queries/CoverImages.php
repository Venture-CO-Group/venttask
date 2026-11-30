<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Queries;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\ScanStatus;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * spec 23.2 T7 (rule 9): a board card's cover is the thumbnail variant of a clean image attached
 * to the task itself — never the original, never before or after a scan said otherwise.
 * Read inside the workspace scope; the caller has checked the task's visibility.
 */
final class CoverImages
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly FileStorage $storage,
    ) {}

    /** May this file be the task's cover now? */
    public function allowed(string $taskId, string $fileId): bool
    {
        return $this->usable()->where('id', $fileId)->where('task_id', $taskId)->exists();
    }

    /**
     * The covers that can be shown now, with a short-lived thumbnail URL.
     *
     * @param  array<string, string>  $fileByTask  task id → cover_file_id
     * @return array<string, array{file_id: string, name: string, url: string}> task id → cover
     */
    public function forTasks(array $fileByTask): array
    {
        if ($fileByTask === []) {
            return [];
        }
        $ttl = (int) config('venttask.files.presign_seconds');
        $out = [];
        foreach ($this->usable()->whereIn('id', array_values($fileByTask))->get(['id', 'task_id', 'name', 'thumbnail_key']) as $f) {
            $task = trim((string) $f->task_id);
            if (($fileByTask[$task] ?? null) === trim((string) $f->id)) {
                $out[$task] = ['file_id' => trim((string) $f->id), 'name' => (string) $f->name, 'url' => $this->storage->presignPreview((string) $f->thumbnail_key, $ttl)];
            }
        }

        return $out;
    }

    private function usable(): Builder
    {
        return $this->db->table('files')->whereNull('deleted_at')->where('upload_status', 'complete')
            ->where('scan_status', ScanStatus::Clean->value)->whereNotNull('thumbnail_key')->where('mime', 'like', 'image/%');
    }
}

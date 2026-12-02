<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure;

use App\Modules\Files\Application\Jobs\ForgetUploadKey;
use App\Modules\Files\Domain\Contracts\DocFileBytes;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/** Reads the keys inside the caller's scope; the deletions run from the queue after the commit. */
final class DatabaseDocFileBytes implements DocFileBytes
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function releaseDocs(array $docIds): int
    {
        $count = 0;
        foreach (array_chunk($docIds, 1000) as $chunk) {
            $count += $this->release($this->db->table('files')->whereIn('doc_id', $chunk)->get(['storage_key', 'thumbnail_key', 'upload_status']));
        }

        return $count;
    }

    public function releaseProjects(array $projectIds): int
    {
        $count = 0;
        foreach (array_chunk($projectIds, 1000) as $chunk) {
            $count += $this->release($this->db->table('files as f')->join('project_docs as d', 'd.id', '=', 'f.doc_id')
                ->whereIn('d.project_id', $chunk)->get(['f.storage_key', 'f.thumbnail_key', 'f.upload_status']));
        }

        return $count;
    }

    /** @param  Collection<int, \stdClass>  $files */
    private function release(Collection $files): int
    {
        $count = 0;
        foreach ($files as $file) {
            // An upload still under way may arrive after its row is gone: its key is forgotten only
            // once the presigned PUT can no longer be used.
            $wait = $file->upload_status === 'complete' ? 0 : (int) config('venttask.files.presign_seconds') + 60;
            foreach (array_filter([(string) $file->storage_key, $file->thumbnail_key === null ? null : (string) $file->thumbnail_key]) as $key) {
                ForgetUploadKey::dispatch($key)->delay(now()->addSeconds($wait))->afterCommit();
                $count++;
            }
        }

        return $count;
    }
}

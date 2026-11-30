<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure;

use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Files\Application\Jobs\ScanFile;
use App\Modules\Files\Application\Queries\StorageUsage;
use App\Modules\Files\Domain\Contracts\FileImports;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class StorageFileImports implements FileImports
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly FileStorage $storage,
        private readonly Billing $billing,
        private readonly StorageUsage $usage,
    ) {}

    public function store(WorkspaceContext $context, string $taskId, string $name, string $bytes, ?string $origin = null): ?string
    {
        $name = mb_substr(trim($name) !== '' ? trim($name) : 'attachment', 0, 255);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $limits = $this->billing->entitlementsFor((string) $context->workspaceId);
        $used = $this->usage->bytes((string) $context->workspaceId);
        if (in_array($extension, (array) config('venttask.files.blocked_extensions'), true)
            || strlen($bytes) > $limits->int('file.max_mb') * 1024 * 1024
            || $used + strlen($bytes) > $limits->int('storage.gb') * 1024 * 1024 * 1024) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
        $id = (string) Str::ulid();
        $key = $context->workspaceId.'/'.$taskId.'/'.$id.'/'.Str::lower(Str::random(40)); // no file name in the key (spec 9)
        $this->storage->put($key, $bytes, $mime);
        $this->db->table('files')->insert([
            'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'uploaded_by' => $context->sub,
            'name' => $name, 'mime' => mb_substr($mime, 0, 127), 'bytes' => strlen($bytes), 'storage_key' => $key,
            'upload_status' => 'complete', 'scan_status' => 'pending', 'origin' => $origin === 'email' ? 'email' : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        ScanFile::dispatch((string) $context->workspaceId, $id)->afterCommit();

        return $id;
    }

    public function remove(WorkspaceContext $context, array $fileIds): void
    {
        foreach (array_chunk($fileIds, 1000) as $chunk) {
            $this->db->table('files')->whereIn('id', $chunk)->whereNull('deleted_at')->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use Illuminate\Database\ConnectionInterface;

/**
 * spec 18 + M6.10 (extra 1): the files the person uploaded — to a task or to a project post — for
 * the personal data export: what each is and where it is, never the bytes or the storage key.
 */
final class FileData implements PersonalDataSource
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function section(): string
    {
        return 'files';
    }

    public function for(string $sub): array
    {
        return array_map(fn (object $r): array => array_filter([
            'id' => trim((string) $r->id),
            'task_id' => $r->task_id === null ? null : trim((string) $r->task_id),
            'post_id' => $r->post_id === null ? null : trim((string) $r->post_id),
            // M7.2 (c): a file on a project doc.
            'doc_id' => $r->doc_id === null ? null : trim((string) $r->doc_id),
            'name' => (string) $r->name,
            'mime' => (string) $r->mime,
            'bytes' => (int) $r->bytes,
            'created_at' => (string) $r->created_at,
        ], fn ($v): bool => $v !== null), $this->db->select(
            "select id, task_id, post_id, doc_id, name, mime, bytes, created_at from files where uploaded_by = ? and deleted_at is null and upload_status = 'complete' order by created_at",
            [$sub],
        ));
    }
}

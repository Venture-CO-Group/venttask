<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * The bytes that count against a workspace's storage quota (spec 9): every file row — a member's
 * unfinished upload is a reservation — EXCEPT an unfinished upload from a public form (final M6
 * review, S1): outsiders must not be able to fill the quota with announced-but-never-sent files.
 * A form upload counts once it completes, and its quota is checked then, against what arrived.
 */
final class StorageUsage
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function bytes(string $workspaceId): int
    {
        return (int) $this->db->table('files')->where('workspace_id', $workspaceId)
            ->where(fn ($q) => $q->whereNull('origin')->orWhere('origin', '<>', 'form')->orWhere('upload_status', 'complete'))
            ->sum('bytes');
    }
}

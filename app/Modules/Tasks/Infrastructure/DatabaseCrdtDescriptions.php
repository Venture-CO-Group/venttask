<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Tasks\Application\Actions\CheckpointDescription;
use App\Modules\Tasks\Domain\Contracts\CrdtDescriptions;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** CrdtDescriptions on the tasks table (RLS: the caller's workspace scope); writes go through CheckpointDescription. */
final class DatabaseCrdtDescriptions implements CrdtDescriptions
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly CheckpointDescription $checkpoints,
    ) {}

    public function fingerprint(string $taskId): ?string
    {
        return CheckpointDescription::fingerprintOf($this->db, $taskId);
    }

    public function canonical(string $taskId): ?array
    {
        $row = $this->db->table('tasks')->where('id', $taskId)->first(['description', 'version', 'description_version']);
        if ($row === null) {
            return null;
        }
        $description = is_string($row->description) ? json_decode($row->description, true) : null;

        return ['description' => is_array($description) ? $description : null, 'version' => (int) $row->version, 'description_version' => (int) $row->description_version];
    }

    public function checkpoint(WorkspaceContext $context, string $taskId, array $document, string $expectedFingerprint, bool $activity): ?array
    {
        return $this->checkpoints->handle($context, $taskId, $document, $expectedFingerprint, $activity);
    }
}

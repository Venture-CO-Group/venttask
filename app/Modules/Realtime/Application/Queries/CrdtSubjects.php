<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Application\Queries;

use App\Modules\Collaboration\Application\Queries\DocFacts;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.10 (ADR-0024): what may be edited together, and who may do what with it — always the subject's
 * own rights (rule 2), checked on every request and on every channel join:
 * - task_description: whoever sees the task reads and follows; who may edit the task writes (TaskAccess);
 * - doc: whoever sees the project reads; its editors write (known here, not wired to HTTP in M7).
 * Call inside the workspace's scope.
 */
final class CrdtSubjects
{
    public const TYPES = ['task_description', 'doc'];

    private const ULID = '/^[0-9A-HJKMNP-TV-Z]{26}$/';

    public function __construct(
        private readonly TaskAccess $tasks,
        private readonly ProjectAccess $projects,
        private readonly DocFacts $docs,
    ) {}

    /** The subjects that have routes and channels now (config venttask.crdt.subjects), while the feature is on. */
    public static function enabled(string $type): bool
    {
        return (bool) config('venttask.features.crdt')
            && in_array($type, self::TYPES, true)
            && in_array($type, (array) config('venttask.crdt.subjects', []), true);
    }

    /** @return array{read: bool, write: bool}|null null: it does not exist for this person (404) */
    public function access(WorkspaceContext $context, string $type, string $id): ?array
    {
        if (preg_match(self::ULID, $id) !== 1) {
            return null;
        }
        $role = match ($type) {
            'task_description' => $this->tasks->roleForId($context, $id),
            'doc' => ($doc = $this->docs->of($id)) === null ? null : $this->projects->roleFor($context, $doc['project_id']),
            default => null,
        };

        return $role === null ? null : ['read' => true, 'write' => $role->canEditTasks()];
    }
}

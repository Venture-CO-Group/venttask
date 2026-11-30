<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * Rule 7 for writes another module makes on a task (its labels, a custom field value — M6.3):
 * inside the writer's transaction, lock the task and compare the version the client sent
 * (If-Match; a stale one is 409 with the task as it is now), then bump it once something changed,
 * so every later write with the old version is stale too.
 */
interface TaskVersions
{
    /**
     * Locks the task row until the transaction ends; returns its version. $expected null: no check
     * (a /v1 caller that sends no If-Match — the header stays optional there).
     *
     * @throws VersionConflict
     */
    public function lock(WorkspaceContext $context, string $taskId, ?int $expected): int;

    /** The task changed: its version goes up by one. Returns the new version. */
    public function bump(string $taskId): int;
}

<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/** Append-only audit trail (CLAUDE.md: every domain write is audited). */
interface AuditLog
{
    /**
     * Must run inside the transaction of the audited change (throws otherwise).
     *
     * @param  string|null  $workspaceId  null = an account-level change (visible to that account only)
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(string $action, ?string $workspaceId, ?string $subjectType = null, ?string $subjectId = null, ?array $before = null, ?array $after = null, ?string $actorSub = null): void;
}

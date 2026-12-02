<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Events;

/**
 * Someone's role in a workspace changed — fired only by the membership mirror's sync
 * (DirectoryMembershipMirror::syncFor), which every role change goes through (Members and ventSSO
 * alike), once per change, after commit. Listeners:
 * - M7.6: a member who becomes a guest loses their API keys at once (owner decision 2026-12-02);
 * - M7.11: a demotion may take away descriptions edited together (realtime revoke, ADR-0024).
 */
final readonly class MemberRoleChanged
{
    public function __construct(public string $workspaceId, public string $sub, public string $from, public string $to) {}
}

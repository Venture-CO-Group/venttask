<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Events;

/**
 * Someone's role in a workspace changed — through Members or in ventSSO (the mirror's sync, which every
 * role change goes through). After commit. M7.6: a member who becomes a guest loses their API keys at
 * once (owner decision 2026-12-02).
 */
final readonly class MemberRoleChanged
{
    public function __construct(public string $workspaceId, public string $sub, public string $from, public string $to) {}
}

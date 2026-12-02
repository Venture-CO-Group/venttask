<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Events;

/**
 * Someone's workspace role changed (through Members or in ventSSO — the mirror's sync), after the
 * commit. M7.11: a demotion (e.g. to guest) may take away what they could see (realtime revoke).
 */
final readonly class MemberRoleChanged
{
    public function __construct(public string $workspaceId, public string $sub, public string $from, public string $to) {}
}

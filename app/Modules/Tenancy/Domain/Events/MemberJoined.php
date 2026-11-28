<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Events;

/** Someone became a member of a workspace (invitation accepted, invite link used) — after commit. */
final readonly class MemberJoined
{
    public function __construct(public string $workspaceId, public string $sub) {}
}

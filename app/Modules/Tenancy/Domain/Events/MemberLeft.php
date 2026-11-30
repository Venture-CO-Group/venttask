<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Events;

/**
 * Someone's membership of a workspace ended — removed or left through Members, or gone from the
 * organisation in ventSSO (the mirror's sync). After commit. $remaining: how many workspaces they
 * still belong to here (0 = none: what was theirs across workspaces, like a Google grant, goes).
 */
final readonly class MemberLeft
{
    public function __construct(public string $workspaceId, public string $sub, public int $remaining) {}
}

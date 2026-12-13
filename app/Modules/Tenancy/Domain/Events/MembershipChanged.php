<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Events;

/**
 * The set of people in a workspace changed in a way no other event announces — ventSSO's membership sync added
 * someone (no invitation or link was used), or an erased account left. After commit. It exists for the seat
 * count (Billing): unlike MemberJoined it is not "someone accepted something", so the listeners that greet a
 * new member (imports, webhooks, automations) do not hear it.
 */
final readonly class MembershipChanged
{
    public function __construct(public string $workspaceId) {}
}

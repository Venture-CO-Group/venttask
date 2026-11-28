<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/** Inviting from another module (the import, on the person's explicit choice — spec 11.2). */
interface MemberInvitations
{
    /** Invites the address as a member; false if it is a member or invited already. */
    public function inviteMember(WorkspaceContext $context, string $email): bool;
}

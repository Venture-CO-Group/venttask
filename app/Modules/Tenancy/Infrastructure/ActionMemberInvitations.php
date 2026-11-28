<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Infrastructure;

use App\Modules\Tenancy\Application\Actions\Invitations;
use App\Modules\Tenancy\Domain\Contracts\MemberInvitations;
use App\Modules\Tenancy\Domain\WorkspaceContext;

final class ActionMemberInvitations implements MemberInvitations
{
    public function __construct(private readonly Invitations $invitations) {}

    public function inviteMember(WorkspaceContext $context, string $email): bool
    {
        return $this->invitations->invite($context, [mb_strtolower($email)], 'member', null, null, [])['invited'] !== [];
    }
}

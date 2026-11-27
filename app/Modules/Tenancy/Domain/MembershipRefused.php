<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A membership change the rules do not allow (spec 5.3–5.4); the code says which. */
final class MembershipRefused extends HttpException implements HasErrorCode
{
    private function __construct(int $status, private readonly string $failure, string $message)
    {
        parent::__construct($status, $message);
    }

    public function errorCode(): string
    {
        return $this->failure;
    }

    public static function lastOwner(): self
    {
        return new self(409, 'last_owner', 'A workspace needs at least one owner.');
    }

    public static function handoverRequired(): self
    {
        return new self(422, 'handover_required', 'Choose what happens to the open tasks.');
    }

    public static function invitationGone(): self
    {
        return new self(410, 'invitation_gone', 'This invitation is no longer valid.');
    }

    public static function otherAddress(): self
    {
        return new self(403, 'invitation_other_address', 'This invitation was sent to another address.');
    }

    public static function domainNotAllowed(): self
    {
        return new self(403, 'invite_link_domain', 'This invite link is for another e-mail domain.');
    }

    public static function tooManyInvitations(): self
    {
        return new self(429, 'invitations_limit', 'Too many invitations for now. Try again later.');
    }

    public static function notConfirmed(): self
    {
        return new self(409, 'membership_not_confirmed', 'ventSSO has not confirmed the membership yet. Try again in a moment.');
    }
}

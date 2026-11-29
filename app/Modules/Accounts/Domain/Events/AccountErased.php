<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Domain\Events;

/**
 * ventSSO erased this account (DSAR, spec 18). Each module forgets the rows that were only this
 * person's; what they wrote stays with the workspace under "Deleted user". The former name and
 * address travel in memory only, so invitations and mentions made out to them can go too — never
 * logged, never stored by a listener.
 */
final readonly class AccountErased
{
    public function __construct(
        public string $sub,
        #[\SensitiveParameter] public ?string $email = null,
        #[\SensitiveParameter] public ?string $name = null,
    ) {}
}

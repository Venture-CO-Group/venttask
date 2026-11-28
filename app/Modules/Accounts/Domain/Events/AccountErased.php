<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Domain\Events;

/**
 * ventSSO erased this account (DSAR, spec 18). Each module forgets the rows that were only this
 * person's; what they wrote stays with the workspace. Carries the id only.
 */
final readonly class AccountErased
{
    public function __construct(public string $sub) {}
}

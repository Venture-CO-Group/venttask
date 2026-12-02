<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Infrastructure;

use App\Modules\Accounts\Domain\Contracts\SsoAccountCheck;

/** VENTSSO_RECONCILE_LIVE=false: knows nothing, so the reconcile erases nobody. */
final class NullSsoAccountCheck implements SsoAccountCheck
{
    public function existsMany(array $subs): ?array
    {
        return null;
    }
}

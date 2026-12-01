<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Domain\Contracts;

/**
 * M6.13 (H19): does ventSSO still know this account? The nightly reconcile erases those it does
 * not — a safety net for a missed `user.deleted` webhook. Behind VENTSSO_RECONCILE_LIVE (rule 3).
 */
interface SsoAccountCheck
{
    /** true: ventSSO has the account; false: it does not (404); null: no answer — do nothing. */
    public function exists(string $sub): ?bool;
}

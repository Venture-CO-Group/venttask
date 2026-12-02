<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Domain\Contracts;

/**
 * M6.13 (H19): does ventSSO still know these accounts? The nightly reconcile erases those it does
 * not — a safety net for a missed `user.deleted` webhook. Behind VENTSSO_RECONCILE_LIVE (rule 3).
 *
 * Owner decision 2026-12-02: one batch question (ventSSO v1.12 `POST /api/admin/v1/users/exists`,
 * scope `admin:users:exists`), not a per-person lookup — the key gets no global admin:users:read.
 */
interface SsoAccountCheck
{
    public const MAX_BATCH = 500;

    /**
     * @param  list<string>  $subs  at most MAX_BATCH
     * @return array<string, bool|null>|null per sub: true — ventSSO has the account; false — its row
     *                                       is gone; null — no answer for it (not a ventSSO id). Null
     *                                       for the whole batch: no usable answer (non-200, malformed)
     *                                       — the run must stop and erase nobody.
     */
    public function existsMany(array $subs): ?array;
}

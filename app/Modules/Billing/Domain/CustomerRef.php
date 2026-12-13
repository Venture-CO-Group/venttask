<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

/**
 * ventTask's own reference to a workspace in ventPay: `venttask:ws_<workspace ULID>` (ventPay
 * docs/webhook-consumers.md 3.0.3 — `<app prefix>:<opaque id>`). The prefix is pinned to ventTask's
 * service client in ventPay; anything else (another app's prefix, `[forgotten]`, null) is not ours.
 */
final class CustomerRef
{
    public const PREFIX = 'venttask';

    private const PATTERN = '/^venttask:ws_([0-9A-HJKMNP-TV-Z]{26})$/D';

    public static function forWorkspace(string $workspaceId): string
    {
        return self::PREFIX.':ws_'.strtoupper($workspaceId);
    }

    /** The workspace id of one of our references, or null for anything that is not exactly ours. */
    public static function workspaceId(mixed $customerRef): ?string
    {
        if (! is_string($customerRef) || preg_match(self::PATTERN, $customerRef, $m) !== 1) {
            return null;
        }

        return $m[1];
    }
}

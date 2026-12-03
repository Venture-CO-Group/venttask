<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

use App\Modules\Platform\Domain\Secret;

/**
 * ADR-0021: an endpoint's signing secret — `vtwh_` + 32 random bytes in base64url (43 characters).
 * Shown once (on create and on rotation); stored only sealed (KEK) with its first PREFIX characters
 * readable for recognising it.
 */
final class WebhookSecret
{
    public const PREFIX = 'vtwh_';

    public const SHOWN = 12;

    /** @return array{secret: Secret, prefix: string} */
    public static function generate(): array
    {
        $value = self::PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return ['secret' => new Secret($value), 'prefix' => substr($value, 0, self::SHOWN)];
    }

    /** The seal's associated data: binds the envelope to its workspace and endpoint row. */
    public static function aad(string $workspaceId, string $endpointId): string
    {
        return "venttask:webhook:{$workspaceId}:{$endpointId}";
    }
}

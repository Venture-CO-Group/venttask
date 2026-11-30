<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain;

/**
 * One browser's push subscription, decrypted for the moment of sending. Never logged: the endpoint
 * is a bearer capability for that browser (log the id).
 */
final readonly class PushDevice
{
    public function __construct(
        public string $id,
        public string $endpoint,
        public string $p256dh,
        public string $auth,
    ) {}

    public function __debugInfo(): array
    {
        return ['id' => $this->id];
    }
}

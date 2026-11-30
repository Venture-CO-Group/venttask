<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain\Contracts;

use App\Modules\Notifications\Domain\PushDevice;
use App\Modules\Notifications\Domain\PushOutcome;

/**
 * M6.7 E5: wakes one browser's service worker through its push service (Web Push, RFC 8030 + VAPID,
 * RFC 8292). The message carries no payload at all — the worker fetches the localised, content-free
 * line from ventTask itself (PushLines), so nothing about the work ever passes through the push
 * service. Live only behind WEB_PUSH_LIVE (HUMAN-QUEUE H39); the Null driver otherwise.
 */
interface PushSender
{
    public function send(PushDevice $device): PushOutcome;
}

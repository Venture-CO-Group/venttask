<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Infrastructure;

use App\Modules\Notifications\Domain\Contracts\PushSender;
use App\Modules\Notifications\Domain\PushDevice;
use App\Modules\Notifications\Domain\PushOutcome;
use Illuminate\Support\Facades\Log;

/**
 * WEB_PUSH_LIVE=false (HUMAN-QUEUE H39): nothing leaves; the device id is logged (never the
 * endpoint), and the attempts are kept for tests. Everything before it — who, when, which lines —
 * runs exactly as it would live, so the service worker's fetch can be tried end to end.
 */
class NullPushSender implements PushSender
{
    /** @var list<string> device ids, in order */
    public array $sent = [];

    /** @var array<string, PushOutcome> device id → the outcome a test wants */
    public array $outcomes = [];

    public function send(PushDevice $device): PushOutcome
    {
        $this->sent[] = $device->id;
        Log::info('push.null_driver', ['event' => 'push.skipped', 'device_id' => $device->id, 'todo' => 'WEB_PUSH_LIVE=false — HUMAN-QUEUE H39']);

        return $this->outcomes[$device->id] ?? PushOutcome::Sent;
    }
}

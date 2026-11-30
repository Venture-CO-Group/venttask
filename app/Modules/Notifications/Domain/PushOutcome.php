<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain;

enum PushOutcome: string
{
    /** The push service took it. */
    case Sent = 'sent';
    /** The subscription is gone for good (404 / 410, or an endpoint we never call): forget the device. */
    case Gone = 'gone';
    /** Worth another try later (network, the push service's load). */
    case Failed = 'failed';
}

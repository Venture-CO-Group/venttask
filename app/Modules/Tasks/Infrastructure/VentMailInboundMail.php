<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Tasks\Domain\Contracts\InboundMail;

/**
 * ventMail routes <token>@in.task.ventureco.app to our signed webhook (VENTMAIL_INBOUND_LIVE, a human
 * step — H40). The webhook still needs its secret (VENTMAIL_INBOUND_SECRET): without it, nothing is accepted.
 */
final class VentMailInboundMail implements InboundMail
{
    public function accepting(): bool
    {
        return (string) config('venttask.ventmail.inbound_secret') !== '';
    }

    public function domain(): string
    {
        return (string) config('venttask.ventmail.inbound_domain');
    }
}

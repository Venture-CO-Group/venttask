<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Tasks\Domain\Contracts\InboundMail;

/** ventMail's inbound routing is not live yet (H40): addresses exist, nothing arrives. TODO ventMail */
final class NullInboundMail implements InboundMail
{
    public function accepting(): bool
    {
        return false;
    }

    public function domain(): string
    {
        return (string) config('venttask.ventmail.inbound_domain');
    }
}

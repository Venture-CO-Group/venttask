<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

/**
 * M6.8 I2 (rule 3: e-mail belongs to ventMail): mail to a personal address reaches ventTask only
 * through ventMail's inbound routing, as a signed webhook (POST /hooks/ventmail/inbound, HUMAN-QUEUE
 * H40). ventTask never runs a mail server or reads a mailbox. Until ventMail routes the domain the
 * Null driver says so: the settings show "Waiting for ventMail inbound" and the webhook does not exist.
 */
interface InboundMail
{
    /** Whether ventMail routes the inbound domain to us (the address is live). */
    public function accepting(): bool;

    /** The domain of the personal addresses: <token>@{domain}. */
    public function domain(): string;
}

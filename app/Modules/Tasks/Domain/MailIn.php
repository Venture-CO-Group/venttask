<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

/**
 * M6.8 I2 e-mail to task behind `venttask.features.mail_in` (env VENTTASK_MAIL_IN, default off).
 * Owner, 2026-11-30: not needed now — backlog M7 until ventMail's inbound side is ready (HUMAN-QUEUE H40).
 * Off: no Settings card, the webhook and the personal address API answer 404, no address is made.
 */
final class MailIn
{
    public static function enabled(): bool
    {
        return (bool) config('venttask.features.mail_in');
    }
}

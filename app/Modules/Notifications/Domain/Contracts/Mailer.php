<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain\Contracts;

interface Mailer
{
    /**
     * @param  array<string, scalar|null>  $variables
     */
    public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void;
}

<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Infrastructure;

use App\Modules\Notifications\Domain\Contracts\Mailer;
use Illuminate\Support\Facades\Log;

class NullMailer implements Mailer
{
    /** @var list<array{template: string, locale: string, idempotency_key: string}> */
    public array $sent = [];

    public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void
    {
        foreach ($this->sent as $previous) {
            if ($previous['idempotency_key'] === $idempotencyKey) {
                return;
            }
        }

        $this->sent[] = ['template' => $template, 'locale' => $locale, 'idempotency_key' => $idempotencyKey];

        Log::info('mail.null_driver', [
            'event' => 'mail.skipped',
            'template' => $template,
            'locale' => $locale,
            'idempotency_key' => $idempotencyKey,
            'todo' => 'VENTMAIL_LIVE=false — HUMAN-QUEUE H4',
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Infrastructure;

use App\Modules\Notifications\Domain\Contracts\Mailer;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Log;

/**
 * ventMail's Messages API (its spec 8): a stored template by name, its variables, the transactional
 * channel, an Idempotency-Key. ventMail renders and sends; nothing here is HTML or a mail transport. Off until a
 * human turns VENTMAIL_LIVE on (HUMAN-QUEUE H4).
 */
final class VentMailMailer implements Mailer
{
    public function __construct(
        private readonly Http $http,
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $from,
    ) {}

    public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void
    {
        $fields = ['channel' => 'transactional', 'from' => $this->from, 'to' => $to, 'template' => "{$template}", 'o:tag' => 'venttask', 'v:locale' => $locale];
        foreach ($variables as $name => $value) {
            $fields["vars[{$name}]"] = (string) ($value ?? '');
        }
        $this->http->baseUrl($this->baseUrl)->withToken($this->apiKey)->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->asForm()->timeout(10)->retry(2, 500, throw: false)->post('/v1/messages', $fields)->throw();
        Log::info('mail.sent', ['event' => 'mail.sent', 'template' => $template, 'locale' => $locale, 'idempotency_key' => $idempotencyKey]);
    }
}

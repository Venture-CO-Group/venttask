<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Infrastructure;

use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Notifications\Domain\MailRejected;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * ventMail's Messages API (its OpenAPI `POST /v1/messages`): a stored template by name, the
 * transactional channel, an Idempotency-Key. The variables go in `t:variables` — used only for
 * rendering and never echoed in ventMail's events — because they carry links with tokens and
 * people's names. ventMail renders and sends; nothing here is HTML or a mail transport.
 * Off until VENTMAIL_LIVE is on (HUMAN-QUEUE H4).
 */
final class VentMailMailer implements Mailer
{
    /** A key already used for a letter: that letter left, so this one is done. */
    private const ALREADY_SENT = 'IDEMPOTENCY_KEY_REUSED';

    public function __construct(
        private readonly Http $http,
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $from,
    ) {}

    public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void
    {
        $render = array_map(fn ($value): string => (string) ($value ?? ''), $variables);
        $fields = array_filter([
            'from' => $this->from,
            'to' => $to,
            'subject' => $render['subject'] ?? null,
            'template' => $template,
            'o:tag' => 'venttask',
            'o:channel' => 'transactional',
            'v:locale' => $locale,
            't:variables' => json_encode($render, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ], fn ($value): bool => $value !== null);

        $response = $this->http->baseUrl($this->baseUrl)->withToken($this->apiKey)->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->asForm()->timeout(10)->retry(2, 500, fn ($e): bool => ! $e instanceof RequestException || $this->transient($e->response), throw: false)->post('/v1/messages', $fields);

        $code = $this->codeOf($response);
        if ($response->successful() || ($response->status() === 409 && $code === self::ALREADY_SENT)) {
            Log::info('mail.sent', ['event' => 'mail.sent', 'template' => $template, 'locale' => $locale, 'idempotency_key' => $idempotencyKey, 'replayed' => ! $response->successful()]);

            return;
        }
        // 408, 409 "in progress", 429 and 5xx pass; the next run tries again with the same key.
        if ($response->clientError() && ! $this->transient($response)) {
            Log::warning('mail.rejected', ['event' => 'mail.rejected', 'template' => $template, 'status' => $response->status(), 'code' => $code, 'idempotency_key' => $idempotencyKey]);

            throw new MailRejected($response->status(), $code);
        }
        $response->throw();
    }

    /** Worth another try with the same key: the network, ventMail's load, or a parallel send still deciding. */
    private function transient(Response $response): bool
    {
        return $response->serverError() || in_array($response->status(), [408, 429], true)
            || ($response->status() === 409 && $this->codeOf($response) !== self::ALREADY_SENT);
    }

    private function codeOf(Response $response): string
    {
        $code = $response->json('error.code');

        return is_string($code) ? $code : 'unknown';
    }
}

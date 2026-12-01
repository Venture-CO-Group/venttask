<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Tasks\Application\Actions\ReceiveInboundMail;
use App\Modules\Tasks\Domain\Contracts\InboundMail;
use App\Modules\Tasks\Domain\InboundMessage;
use App\Modules\Tasks\Domain\MailIn;
use App\Modules\Tasks\Infrastructure\VentMailWebhookSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * POST /hooks/ventmail/inbound — M6.8 I2: ventMail delivers an e-mail sent to a personal address
 * (payload venttask-inbound/1, HUMAN-QUEUE H40). No session, no CSRF: the HMAC signature over
 * "<t>.<raw body>" (at most five minutes old) is the proof. Until ventMail routes the domain (the Null
 * driver) or without a secret, the endpoint does not exist (404). Oversized → 413, bad signature → 401,
 * malformed → 422; otherwise always 202 with an empty body — whether a task was made or the message was
 * dropped (unknown address, unverified or spoofed sender) is never told.
 */
final class InboundMailWebhookController
{
    public function __invoke(Request $request, InboundMail $inbound, ReceiveInboundMail $receive): JsonResponse
    {
        // The feature flag first (backlog M7, owner 2026-11-30): off, the endpoint does not exist — nothing is read.
        abort_unless(MailIn::enabled(), 404);
        $secret = (string) config('venttask.ventmail.inbound_secret');
        abort_if($secret === '' || ! $inbound->accepting(), 404);

        $max = (int) config('venttask.integrations.inbound_max_body_mb') * 1024 * 1024;
        if ((int) $request->header('Content-Length', '0') > $max) {
            return self::error(413, 'payload_too_large');
        }
        $raw = $request->getContent();
        if (strlen($raw) > $max) {
            return self::error(413, 'payload_too_large');
        }
        if (! VentMailWebhookSignature::valid($raw, (string) $request->header('X-VentMail-Signature', ''), $secret)) {
            return self::error(401, 'signature_invalid');
        }
        $payload = json_decode($raw, true);
        try {
            if (! is_array($payload) || ($payload['format'] ?? null) !== 'venttask-inbound/1') {
                throw new InvalidArgumentException('format');
            }
            $message = InboundMessage::fromPayload($payload, $inbound->domain());
        } catch (InvalidArgumentException $e) {
            return self::error(422, 'payload_invalid', $e->getMessage());
        }
        $receive->handle($message);

        return new JsonResponse(null, 202);
    }

    private static function error(int $status, string $code, ?string $field = null): JsonResponse
    {
        return new JsonResponse(['message' => $code, 'errors' => $field === null ? (object) [] : [$field => [$code]], 'code' => $code], $status);
    }
}

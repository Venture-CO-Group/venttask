<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Application\Actions\HandleVentPayEvent;
use App\Modules\Billing\Infrastructure\VentPayWebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * POST /webhooks/ventpay (spec 17) — ventPay's signed events. Without a configured secret the endpoint
 * does not exist (404). The v2 signature covers the event id and type (ventPay webhook-consumers.md
 * 1.1); a bad one is 401. The work is queued: the answer is a quick 204 (ventPay cuts at 10 s).
 */
final class VentPayWebhookController
{
    private const MAX_BODY = 65536;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __invoke(Request $request, HandleVentPayEvent $events): Response
    {
        $secret = (string) config('venttask.ventpay.webhook_secret');
        abort_if($secret === '', 404);
        $raw = $request->getContent();
        abort_if(strlen($raw) > self::MAX_BODY, 413);
        $eventId = (string) $request->header('X-VentPay-Event-Id');
        $type = (string) $request->header('X-VentPay-Event');
        if (! VentPayWebhookSignature::valid((string) $request->header('X-VentPay-Signature-V2'), $eventId, $type, $raw, $secret, (int) config('venttask.ventpay.signature_tolerance', 300))) {
            // The key version is support's clue during a rotation; nothing else from the request is logged.
            Log::warning('ventpay.webhook_signature_rejected', ['event' => 'ventpay.webhook_signature_rejected', 'key_version' => mb_substr((string) $request->header('X-VentPay-Key-Version'), 0, 16)]);
            abort(401);
        }
        $payload = json_decode($raw, true);
        if (preg_match(self::UUID, $eventId) !== 1 || preg_match('/^[a-z_]+(\.[a-z_]+)*$/D', $type) !== 1 || strlen($type) > 64 || ! is_array($payload)) {
            abort(422);
        }
        $events->handle($eventId, $type, $payload);

        return response()->noContent();
    }
}

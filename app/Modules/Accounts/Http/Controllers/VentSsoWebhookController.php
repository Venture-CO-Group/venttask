<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Application\Actions\HandleVentSsoEvent;
use App\Modules\Accounts\Infrastructure\VentSsoWebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * POST /hooks/ventsso — ventSSO's signed webhooks (HMAC-SHA256 over "<t>.<raw body>", at most five
 * minutes old). Without a configured secret the endpoint does not exist (404); a bad signature is 401.
 */
final class VentSsoWebhookController
{
    public function __invoke(Request $request, HandleVentSsoEvent $events): Response
    {
        $secret = (string) config('services.ventsso.webhook_secret');
        abort_if($secret === '', 404);

        $raw = $request->getContent();
        if (! VentSsoWebhookSignature::valid($raw, (string) $request->header('X-VentSSO-Signature'), $secret)) {
            abort(401);
        }
        $event = json_decode($raw, true);
        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null) || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $event['id']) !== 1) {
            abort(422);
        }
        $events->handle($event['id'], $event['type'], is_array($event['data'] ?? null) ? $event['data'] : []);

        return response()->noContent();
    }
}

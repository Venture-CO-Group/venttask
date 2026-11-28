<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Application\Actions\HandleVentSsoEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * POST /hooks/ventsso — ventSSO's signed webhooks (HMAC-SHA256 over "<t>.<raw body>", at most five
 * minutes old). Without a configured secret the endpoint does not exist (404); a bad signature is 401.
 */
final class VentSsoWebhookController
{
    private const TOLERANCE_SECONDS = 300;

    public function __invoke(Request $request, HandleVentSsoEvent $events): Response
    {
        $secret = (string) config('services.ventsso.webhook_secret');
        abort_if($secret === '', 404);

        $raw = $request->getContent();
        if (! self::signed($raw, (string) $request->header('X-VentSSO-Signature'), $secret)) {
            abort(401);
        }
        $event = json_decode($raw, true);
        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null) || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $event['id']) !== 1) {
            abort(422);
        }
        $events->handle($event['id'], $event['type'], is_array($event['data'] ?? null) ? $event['data'] : []);

        return response()->noContent();
    }

    private static function signed(string $raw, string $header, string $secret): bool
    {
        if (preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m) !== 1) {
            return false;
        }
        if (abs(time() - (int) $m[1]) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $m[1].'.'.$raw, $secret), $m[2]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Infrastructure;

use App\Modules\Notifications\Domain\Contracts\PushSender;
use App\Modules\Notifications\Domain\PushDevice;
use App\Modules\Notifications\Domain\PushEndpoint;
use App\Modules\Notifications\Domain\PushOutcome;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Web Push without a payload (RFC 8030): an empty POST to the subscription's endpoint, authorised
 * with VAPID (RFC 8292 — an ES256 JWT for the push service's origin, signed by firebase/php-jwt over
 * OpenSSL, plus our public key). No message body means no message encryption (RFC 8291): the
 * browser's keys are kept only for a later payload, and nothing about the work reaches the push
 * service. The service worker fetches its content-free line from ventTask. Behind WEB_PUSH_LIVE.
 */
final class VapidPushSender implements PushSender
{
    /** A day: a push that waited longer is not worth showing (the Inbox has it). */
    private const TTL = 86400;

    /**
     * @param  string  $publicKey  base64url, the uncompressed P-256 point browsers subscribed with
     * @param  string  $privateKeyPem  the matching private key (PEM)
     * @param  list<string>  $hosts  the push services we ever call
     */
    public function __construct(
        private readonly Http $http,
        private readonly string $publicKey,
        private readonly string $privateKeyPem,
        private readonly string $subject,
        private readonly array $hosts,
    ) {
        if ($publicKey === '' || $privateKeyPem === '') {
            throw new RuntimeException('WEB_PUSH_LIVE needs VAPID_PUBLIC_KEY and VAPID_PRIVATE_KEY (HUMAN-QUEUE H39).');
        }
    }

    public function send(PushDevice $device): PushOutcome
    {
        // Checked when stored, and again here: the server only ever calls a known push service.
        if (! PushEndpoint::allowed($device->endpoint, $this->hosts)) {
            Log::warning('push.endpoint_refused', ['event' => 'push.endpoint_refused', 'device_id' => $device->id]);

            return PushOutcome::Gone;
        }
        try {
            $response = $this->http->withHeaders([
                'Authorization' => 'vapid t='.$this->token($device->endpoint).', k='.$this->publicKey,
                'TTL' => (string) self::TTL,
                'Urgency' => 'normal',
            ])->withBody('', 'application/octet-stream')->timeout(10)->withoutRedirecting()->post($device->endpoint);
        } catch (Throwable $e) {
            Log::warning('push.failed', ['event' => 'push.failed', 'device_id' => $device->id, 'error' => $e::class]);

            return PushOutcome::Failed;
        }
        if ($response->successful()) {
            return PushOutcome::Sent;
        }
        if (in_array($response->status(), [404, 410], true)) {
            return PushOutcome::Gone; // unsubscribed or expired: the browser will not hear from this endpoint again
        }
        Log::warning('push.failed', ['event' => 'push.failed', 'device_id' => $device->id, 'status' => $response->status()]);

        return PushOutcome::Failed;
    }

    /** RFC 8292 §2: aud = the push service's origin, exp ≤ 24 h, sub = a contact for the push service. */
    private function token(string $endpoint): string
    {
        $parts = (array) parse_url($endpoint);
        $claims = ['aud' => 'https://'.strtolower((string) ($parts['host'] ?? '')), 'exp' => time() + 12 * 3600, 'sub' => $this->subject];

        return JWT::encode($claims, $this->privateKeyPem, 'ES256');
    }
}

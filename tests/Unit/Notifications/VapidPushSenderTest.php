<?php

declare(strict_types=1);

use App\Modules\Notifications\Domain\PushDevice;
use App\Modules\Notifications\Domain\PushEndpoint;
use App\Modules\Notifications\Domain\PushOutcome;
use App\Modules\Notifications\Infrastructure\VapidPushSender;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Tests\TestCase;

uses(TestCase::class);

/*
 * M6.7 E5: the live Web Push sender (behind WEB_PUSH_LIVE, H39). No payload is sent, so there is no
 * RFC 8291 message encryption to get wrong; what remains is VAPID (RFC 8292): an ES256 JWT for the
 * push service's origin, verified here with the matching public key, and the SSRF guard.
 */
const HOSTS = ['fcm.googleapis.com', '*.push.apple.com'];

/** @return array{0: string, 1: string, 2: string} private PEM, public PEM, public key base64url (uncompressed point) */
function vapidKeys(): array
{
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    openssl_pkey_export($key, $private);
    $details = openssl_pkey_get_details($key);
    $point = "\x04".str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

    return [$private, $details['key'], rtrim(strtr(base64_encode($point), '+/', '-_'), '=')];
}

function vapidDevice(string $endpoint = 'https://fcm.googleapis.com/fcm/send/abc:def'): PushDevice
{
    return new PushDevice('01JDEVICE0000000000000000A', $endpoint, str_repeat('B', 87), str_repeat('a', 22));
}

it('posts an empty, VAPID-signed push to the push service', function () {
    [$private, $publicPem, $public] = vapidKeys();
    $http = new Factory;
    $http->fake(['fcm.googleapis.com/*' => $http->response('', 201)]);
    $sender = new VapidPushSender($http, $public, $private, 'mailto:notify@task.ventureco.app', HOSTS);

    expect($sender->send(vapidDevice()))->toBe(PushOutcome::Sent);
    $http->assertSent(function (Request $request) use ($public, $publicPem): bool {
        expect($request->url())->toBe('https://fcm.googleapis.com/fcm/send/abc:def')
            ->and($request->method())->toBe('POST')
            ->and($request->body())->toBe('')
            ->and($request->header('TTL'))->toBe(['86400']);
        preg_match('/^vapid t=([^,]+), k=(.+)$/', $request->header('Authorization')[0], $m);
        expect($m[2])->toBe($public);
        $claims = JWT::decode($m[1], new Key($publicPem, 'ES256'));
        expect($claims->aud)->toBe('https://fcm.googleapis.com')
            ->and($claims->sub)->toBe('mailto:notify@task.ventureco.app')
            ->and($claims->exp)->toBeLessThanOrEqual(time() + 24 * 3600)->toBeGreaterThan(time());

        return true;
    });
});

it('forgets a gone subscription, retries a failure, and never calls an unknown host', function () {
    [$private, , $public] = vapidKeys();
    $http = new Factory;
    $http->fake(['fcm.googleapis.com/fcm/send/gone' => $http->response('', 410), 'fcm.googleapis.com/fcm/send/busy' => $http->response('', 503)]);
    $sender = new VapidPushSender($http, $public, $private, 'mailto:x@example.test', HOSTS);

    expect($sender->send(vapidDevice('https://fcm.googleapis.com/fcm/send/gone')))->toBe(PushOutcome::Gone)
        ->and($sender->send(vapidDevice('https://fcm.googleapis.com/fcm/send/busy')))->toBe(PushOutcome::Failed)
        ->and($sender->send(vapidDevice('https://169.254.169.254/latest')))->toBe(PushOutcome::Gone);
    $http->assertSentCount(2);
});

it('refuses to start without keys', function () {
    new VapidPushSender(new Factory, '', '', 'mailto:x@example.test', HOSTS);
})->throws(RuntimeException::class);

it('allows only the known push services', function (string $url, bool $ok) {
    expect(PushEndpoint::allowed($url, HOSTS))->toBe($ok);
})->with([
    ['https://fcm.googleapis.com/fcm/send/x', true],
    ['https://web.push.apple.com/QG', true], // a subdomain of push.apple.com
    ['https://api.push.apple.com/3/device/x', true],
    ['https://push.apple.com.evil.test/x', false],
    ['https://evilpush.apple.com/x', false],
    ['https://fcm.googleapis.com', false], // no path
    ["https://fcm.googleapis.com/x\n", false],
]);

it('never shows the endpoint when a device is dumped', function () {
    expect(print_r(vapidDevice(), true))->not->toContain('fcm.googleapis.com');
});

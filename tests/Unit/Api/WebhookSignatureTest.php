<?php

declare(strict_types=1);

use App\Modules\Api\Application\Actions\DeliverWebhooks;
use App\Modules\Api\Domain\WebhookSecret;
use App\Modules\Api\Domain\WebhookSignature;
use App\Modules\Platform\Domain\Secret;

/*
 * ADR-0021 signature — known-answer vectors computed outside PHP (Python hmac/hashlib) for
 * HMAC-SHA256(secret, "<t>.<body>"), and the receiver's documented check (hash_equals, 5 minutes).
 */
const KAT_BODY = '{"id":"01JE7K0000000000000000000A","type":"task.created"}';
const KAT_T = 1733150000;
const KAT_ONE = '7d2bab805115ee2f8d10619e215c703ac6b388bd28a6220cf5a9c964ba9f3c90';
const KAT_TWO = 'e8dcb0a22c421ab8abbadc434622680adf4628f33d00d1af8cec7ef85386d011';

it('signs t.body with HMAC-SHA256 exactly like the known-answer vector', function () {
    expect(WebhookSignature::header(KAT_T, KAT_BODY, [new Secret('vtwh_kat_secret_one')]))
        ->toBe('t='.KAT_T.',v1='.KAT_ONE);
});

it('carries both signatures during a rotation, the new one first', function () {
    expect(WebhookSignature::header(KAT_T, KAT_BODY, [new Secret('vtwh_kat_secret_two'), new Secret('vtwh_kat_secret_one')]))
        ->toBe('t='.KAT_T.',v1='.KAT_TWO.',v1='.KAT_ONE);
});

it('verifies with either secret during the overlap, and with neither after a change of body or secret', function () {
    $header = 't='.KAT_T.',v1='.KAT_TWO.',v1='.KAT_ONE;

    expect(WebhookSignature::verify($header, KAT_BODY, 'vtwh_kat_secret_one', KAT_T + 10))->toBeTrue()
        ->and(WebhookSignature::verify($header, KAT_BODY, 'vtwh_kat_secret_two', KAT_T + 10))->toBeTrue()
        ->and(WebhookSignature::verify($header, KAT_BODY.' ', 'vtwh_kat_secret_one', KAT_T))->toBeFalse()
        ->and(WebhookSignature::verify($header, KAT_BODY, 'vtwh_kat_secret_three', KAT_T))->toBeFalse();
});

it('refuses a signature outside the 5-minute tolerance and a header without t', function () {
    $header = 't='.KAT_T.',v1='.KAT_ONE;

    expect(WebhookSignature::verify($header, KAT_BODY, 'vtwh_kat_secret_one', KAT_T + 301))->toBeFalse()
        ->and(WebhookSignature::verify($header, KAT_BODY, 'vtwh_kat_secret_one', KAT_T - 301))->toBeFalse()
        ->and(WebhookSignature::verify('v1='.KAT_ONE, KAT_BODY, 'vtwh_kat_secret_one', KAT_T))->toBeFalse();
});

it('sends the event, the delivery id and a fresh signature as headers', function () {
    $headers = DeliverWebhooks::headers('task.created', '01JE7K0000000000000000000B', KAT_BODY, [new Secret('vtwh_kat_secret_one')], KAT_T);

    expect($headers)->toMatchArray([
        'Content-Type' => 'application/json',
        'X-VentTask-Event' => 'task.created',
        'X-VentTask-Delivery' => 'dlv_01JE7K0000000000000000000B',
        'X-VentTask-Signature' => 't='.KAT_T.',v1='.KAT_ONE,
    ]);
});

it('makes a vtwh_ secret of 32 random bytes and keeps only a short prefix readable', function () {
    $a = WebhookSecret::generate();
    $b = WebhookSecret::generate();

    expect($a['secret']->reveal())->toMatch('/^vtwh_[A-Za-z0-9_-]{43}$/')
        ->and($a['prefix'])->toBe(substr($a['secret']->reveal(), 0, 12))
        ->and($a['secret']->reveal())->not->toBe($b['secret']->reveal())
        ->and((string) $a['secret'])->toBe('[secret]')
        ->and(WebhookSecret::aad('W', 'E'))->toBe('venttask:webhook:W:E');
});

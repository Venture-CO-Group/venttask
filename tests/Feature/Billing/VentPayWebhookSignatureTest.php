<?php

declare(strict_types=1);

use App\Modules\Billing\Infrastructure\VentPayWebhookSignature;
use Carbon\CarbonImmutable;

/*
 * ventPay webhook-consumers.md 1.1: the v2 signature over "{t}\n{event id}\n{event type}\n{raw body}",
 * the hex key as it is, ±300 s both ways, any of several v2 during a rotation, constant time.
 */
const VPS_ID = '7d1e4c1a-5b7e-4f3a-9c55-0b8d2f6a1e42';

/** A made-up key of the right shape (64 hex characters), derived here rather than written out. */
function vpsSecret(): string
{
    return hash('sha256', 'venttask-test: ventpay signature key');
}

function vpsSign(string $t, string $body, ?string $secret = null, string $id = VPS_ID, string $type = 'entitlement.changed'): string
{
    return hash_hmac('sha256', $t."\n".$id."\n".$type."\n".$body, $secret ?? vpsSecret());
}

beforeEach(fn () => CarbonImmutable::setTestNow('2026-12-13 10:00:00'));
afterEach(fn () => CarbonImmutable::setTestNow());

it('accepts a correct v2 signature and refuses every alteration', function () {
    $t = (string) now()->getTimestamp();
    $body = '{"customer_ref":"venttask:ws_01JTESTAAAAAAAAAAAAAAAAAAA"}';
    $header = "t={$t},v2=".vpsSign($t, $body);

    expect(VentPayWebhookSignature::valid($header, VPS_ID, 'entitlement.changed', $body, vpsSecret()))->toBeTrue()
        // body, id, type and key each count
        ->and(VentPayWebhookSignature::valid($header, VPS_ID, 'entitlement.changed', $body.' ', vpsSecret()))->toBeFalse()
        ->and(VentPayWebhookSignature::valid($header, '7d1e4c1a-5b7e-4f3a-9c55-0b8d2f6a1e43', 'entitlement.changed', $body, vpsSecret()))->toBeFalse()
        ->and(VentPayWebhookSignature::valid($header, VPS_ID, 'subscription.changed', $body, vpsSecret()))->toBeFalse()
        ->and(VentPayWebhookSignature::valid($header, VPS_ID, 'entitlement.changed', $body, strrev(vpsSecret())))->toBeFalse()
        // the hex key is used as text, not decoded
        ->and(VentPayWebhookSignature::valid("t={$t},v2=".hash_hmac('sha256', $t."\n".VPS_ID."\nentitlement.changed\n".$body, (string) hex2bin(vpsSecret())), VPS_ID, 'entitlement.changed', $body, vpsSecret()))->toBeFalse();
});

it('verifies the fixed cross-repo vector that ventPay\'s own WebhookSignature::signV2() produced', function () {
    // Known answer, computed once in the ventPay repo with App\Modules\Webhooks\Domain\WebhookSignature::signV2()
    // (2026-12-13) over these exact inputs — not with this file's helper, so a drift on either side fails here.
    // The key is derived from a readable phrase; the expected MAC is written in 16-character groups.
    $key = hash('sha256', 'venttask kat v2');
    $t = 1765584000;
    $id = '3f2b6c1e-8a4d-4e5f-9b7a-2c1d0e9f8a7b';
    $body = '{"data":{"customer_ref":"venttask:ws_01JZ0000000000000000000000"}}';
    $expected = implode('', ['d1acd3fda3f98d2d', '17908ddbcc5dba38', '422e3ba4afeca0b8', '8c802902c3456c76']);
    CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($t));

    expect(VentPayWebhookSignature::valid("t={$t},v2={$expected}", $id, 'entitlement.changed', $body, $key))->toBeTrue()
        ->and(VentPayWebhookSignature::valid("t={$t},v2={$expected}", $id, 'entitlement.changed', $body.' ', $key))->toBeFalse();
});

it('refuses a stamp older or newer than 300 seconds, and accepts the edge', function () {
    $body = '{}';
    foreach ([-301 => false, 301 => false, -300 => true, 300 => true] as $shift => $ok) {
        $t = (string) (now()->getTimestamp() + $shift);
        expect(VentPayWebhookSignature::valid("t={$t},v2=".vpsSign($t, $body), VPS_ID, 'entitlement.changed', $body, vpsSecret()))->toBe($ok, "shift {$shift}");
    }
});

it('accepts any one of the rotation\'s signatures, at most four', function () {
    $t = (string) now()->getTimestamp();
    $good = vpsSign($t, '{}');
    $old = str_repeat('0', 64);
    expect(VentPayWebhookSignature::valid("t={$t},v2={$old},v2={$good}", VPS_ID, 'entitlement.changed', '{}', vpsSecret()))->toBeTrue()
        ->and(VentPayWebhookSignature::valid("t={$t},v2={$old},v2={$old},v2={$old},v2={$old},v2={$good}", VPS_ID, 'entitlement.changed', '{}', vpsSecret()))->toBeFalse();
});

it('fails closed on every malformed header, an empty secret or a line break in the id or type', function (string $header) {
    expect(VentPayWebhookSignature::valid($header, VPS_ID, 'entitlement.changed', '{}', vpsSecret()))->toBeFalse();
})->with(function () {
    $t = (string) CarbonImmutable::parse('2026-12-13 10:00:00')->getTimestamp();
    $sig = vpsSign($t, '{}');

    return [
        'empty' => '',
        'no t' => "v2={$sig}",
        'no v2 (v1 only)' => "t={$t},v1={$sig}",
        't twice' => "t={$t},t={$t},v2={$sig}",
        't not digits' => "t=+{$t},v2={$sig}",
        'upper-case hex' => "t={$t},v2=".strtoupper($sig),
        'short signature' => "t={$t},v2=".substr($sig, 1),
        'bare segment' => "t={$t},v2",
    ];
});

it('never passes with an empty secret or a line break in the signed headers', function () {
    $t = (string) now()->getTimestamp();
    expect(VentPayWebhookSignature::valid("t={$t},v2=".hash_hmac('sha256', $t."\n".VPS_ID."\nentitlement.changed\n{}", ''), VPS_ID, 'entitlement.changed', '{}', ''))->toBeFalse()
        ->and(VentPayWebhookSignature::valid("t={$t},v2=".vpsSign($t, '{}', vpsSecret(), VPS_ID."\nx"), VPS_ID."\nx", 'entitlement.changed', '{}', vpsSecret()))->toBeFalse();
});

<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\CustomerRef;
use App\Modules\Billing\Domain\EntitlementMapping;
use App\Modules\Billing\Domain\WebhookEventKey;

/*
 * M5.1 (spec 16): ventPay's features (null = unlimited, 0 = not in the plan) onto ventTask's keys.
 */
const VP_DEFAULTS = ['seats.max' => 1000, 'storage.gb' => 120, 'views.calendar' => true, 'custom_fields.enabled' => true, 'api.enabled' => false];

it('maps limits, unlimited and "not in the plan" by the shape of each key', function () {
    expect(EntitlementMapping::map([
        'seats.max' => 5, 'storage.gb' => null, 'views.calendar' => 0, 'custom_fields.enabled' => null, 'api.enabled' => 3, 'unknown.key' => 7,
    ], VP_DEFAULTS))->toBe([
        'seats.max' => 5, 'storage.gb' => EntitlementMapping::UNLIMITED, 'views.calendar' => false, 'custom_fields.enabled' => true, 'api.enabled' => true,
    ]);
});

it('keeps the default for a key ventPay does not send (fails open)', function () {
    expect(EntitlementMapping::map([], VP_DEFAULTS))->toBe(VP_DEFAULTS);
});

it('always answers every known key with the default\'s type, never more than unlimited, never negative (property)', function () {
    mt_srand(51);
    foreach (range(1, 500) as $_) {
        $features = [];
        foreach (array_keys(VP_DEFAULTS) as $key) {
            $roll = mt_rand(0, 3);
            if ($roll === 0) {
                continue; // absent
            }
            $features[$key] = $roll === 1 ? null : mt_rand(-5, PHP_INT_MAX >> 1);
        }
        $mapped = EntitlementMapping::map($features, VP_DEFAULTS);
        expect(array_keys($mapped))->toBe(array_keys(VP_DEFAULTS));
        foreach ($mapped as $key => $value) {
            expect(gettype($value))->toBe(gettype(VP_DEFAULTS[$key]));
            if (is_int($value)) {
                expect($value)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(EntitlementMapping::UNLIMITED)
                    ->and(is_int($value * 1024 * 1024 * 1024))->toBeTrue(); // storage.gb in bytes stays an integer
            }
            if (array_key_exists($key, $features) && is_bool($value)) {
                expect($value)->toBe($features[$key] === null || $features[$key] > 0);
            }
        }
    }
});

it('names a workspace venttask:ws_<ULID> and recognises only exactly that', function () {
    $id = '01JTESTAAAAAAAAAAAAAAAAAAA';
    expect(CustomerRef::forWorkspace($id))->toBe('venttask:ws_'.$id)
        ->and(CustomerRef::workspaceId('venttask:ws_'.$id))->toBe($id);
    foreach ([null, 42, ['venttask:ws_'.$id], '[forgotten]', 'ventcookie:ws_'.$id, 'venttask2:ws_'.$id, 'venttask:ws_'.$id."\n", 'venttask:ws_'.strtolower($id), 'venttask:tenant_1', ' venttask:ws_'.$id] as $other) {
        expect(CustomerRef::workspaceId($other))->toBeNull();
    }
});

it('turns a ventPay event id into one 26-character marker, the same on every retry', function () {
    $id = '7d1e4c1a-5b7e-4f3a-9c55-0b8d2f6a1e42';
    $key = WebhookEventKey::of($id);
    expect($key)->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/')
        ->and(WebhookEventKey::of($id))->toBe($key)
        ->and(WebhookEventKey::of(strtoupper($id)))->toBe($key)
        ->and(WebhookEventKey::of('7d1e4c1a-5b7e-4f3a-9c55-0b8d2f6a1e43'))->not->toBe($key);
    $seen = [];
    foreach (range(1, 2000) as $i) {
        $seen[WebhookEventKey::of(sprintf('00000000-0000-4000-8000-%012d', $i))] = true;
    }
    expect($seen)->toHaveCount(2000);
});

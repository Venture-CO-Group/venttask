<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\FractionalIndex;

describe('FractionalIndex (ADR-0004)', function () {
    it('makes a first key and keys before and after it', function () {
        $first = FractionalIndex::between(null, null);
        $after = FractionalIndex::between($first, null);
        $before = FractionalIndex::between(null, $first);

        expect(strcmp($before, $first))->toBeLessThan(0)
            ->and(strcmp($first, $after))->toBeLessThan(0);
    });

    it('fits a key between any two neighbours', function () {
        $a = FractionalIndex::between(null, null);
        $b = FractionalIndex::between($a, null);
        $mid = FractionalIndex::between($a, $b);

        expect(strcmp($a, $mid))->toBeLessThan(0)->and(strcmp($mid, $b))->toBeLessThan(0);
    });

    it('keeps the order after 1 000 inserts at the same spot, at the front and at the end', function (string $where) {
        $keys = [FractionalIndex::between(null, null), FractionalIndex::between(FractionalIndex::between(null, null), null)];
        $expected = ['first', 'last'];
        for ($i = 0; $i < 1000; $i++) {
            [$at, $lo, $hi] = match ($where) {
                'front' => [0, null, $keys[0]],
                'end' => [count($keys), $keys[count($keys) - 1], null],
                default => [1, $keys[0], $keys[1]], // always right after the first key
            };
            array_splice($keys, $at, 0, [FractionalIndex::between($lo, $hi)]);
            array_splice($expected, $at, 0, ["n{$i}"]);
        }

        $sorted = $keys;
        usort($sorted, 'strcmp');
        expect($sorted)->toBe($keys)
            ->and(count(array_unique($keys)))->toBe(count($keys))
            ->and(max(array_map('strlen', $keys)))->toBeLessThanOrEqual(255); // the column is varchar(255)
    })->with(['front', 'end', 'middle']);

    it('stays short when every new item goes to the end or the front — 10 000 times (the common case)', function (string $where) {
        $key = FractionalIndex::between(null, null);
        $longest = strlen($key);
        for ($i = 0; $i < 10000; $i++) {
            $next = $where === 'end' ? FractionalIndex::between($key, null) : FractionalIndex::between(null, $key);
            expect($where === 'end' ? strcmp($key, $next) : strcmp($next, $key))->toBeLessThan(0);
            $key = $next;
            $longest = max($longest, strlen($key));
        }
        // The old scheme grew one character every ~6 appends: past 255 after ~1 500 tasks.
        expect($longest)->toBeLessThanOrEqual(4);
    })->with(['end', 'front']);

    it('numbers a list from scratch with the same keys appending would give (re-keying)', function () {
        $key = FractionalIndex::between(null, null);
        expect(FractionalIndex::nth(0))->toBe($key);
        for ($i = 1; $i < 5000; $i++) {
            $key = FractionalIndex::between($key, null);
            expect(FractionalIndex::nth($i))->toBe($key);
        }
    });

    it('refuses keys in the old format', function () {
        expect(fn () => FractionalIndex::between('V', null))->toThrow(InvalidArgumentException::class)
            ->and(fn () => FractionalIndex::between(null, 'zzzzV'))->toThrow(InvalidArgumentException::class);
    });

    it('uses only characters that sort byte-wise the same everywhere (COLLATE "C")', function () {
        $key = FractionalIndex::between(null, null);
        for ($i = 0; $i < 200; $i++) {
            $key = FractionalIndex::between(null, $key);
            expect($key)->toMatch('/^[0-9A-Za-z]+$/');
        }
    });

    it('refuses neighbours in the wrong order', function () {
        $a = FractionalIndex::between(null, null);
        $b = FractionalIndex::between($a, null);

        expect(fn () => FractionalIndex::between($b, $a))->toThrow(InvalidArgumentException::class);
    });
});

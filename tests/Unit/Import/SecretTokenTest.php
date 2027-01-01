<?php

declare(strict_types=1);

use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;
use App\Modules\Import\Infrastructure\ServiceWait;

it('takes one line of visible ASCII only, and never repeats what it refused', function (string $value) {
    expect(fn () => new SecretToken($value))->toThrow(fn (InvalidArgumentException $e) => expect($e->getMessage())->toBe('This is not a token.'));
})->with(["2/12\n34", "2/12\x0034", '2/12 34', 'tökén', '']);

it('never waits inside a web request', function () {
    expect(fn () => ServiceWait::in(false)(60))->toThrow(function (ImportRefused $e): void {
        expect([$e->getStatusCode(), $e->errorCode(), $e->getHeaders()['Retry-After']])->toBe([429, 'import_service_busy', '60']);
    })->and(ServiceWait::timeout(false))->toBeLessThanOrEqual(10);
});

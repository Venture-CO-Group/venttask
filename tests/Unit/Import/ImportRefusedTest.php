<?php

declare(strict_types=1);

use App\Modules\Import\Domain\ImportRefused;

it('has a text for every refusal: the wizard shows any of them next to its source', function () {
    $texts = json_decode((string) file_get_contents(__DIR__.'/../../../lang/en/app.json'), true)['import']['errors'];
    $codes = [];
    foreach ((new ReflectionClass(ImportRefused::class))->getMethods(ReflectionMethod::IS_STATIC) as $make) {
        if ($make->getDeclaringClass()->getName() !== ImportRefused::class) {
            continue;
        }
        $refused = $make->invokeArgs(null, array_fill(0, $make->getNumberOfParameters(), 1));
        assert($refused instanceof ImportRefused);
        $codes[] = $refused->errorCode();
    }
    // Never stored with a source: the first is turned into "choose a column", the second only answers the connect call.
    $elsewhere = ['import_no_title', 'import_api_unavailable'];
    expect(array_values(array_diff($codes, array_keys($texts), $elsewhere)))->toBe([])->and(count($codes))->toBeGreaterThan(10);
});

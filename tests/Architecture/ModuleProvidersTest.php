<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use Tests\TestCase;

uses(TestCase::class);

$root = dirname(__DIR__, 2).'/app/Modules';
$modules = array_map('basename', glob($root.'/*', GLOB_ONLYDIR) ?: []);
sort($modules);

it('knows exactly the sixteen modules of CLAUDE.md', function () use ($modules) {
    expect($modules)->toEqualCanonicalizing([
        'Platform', 'Tenancy', 'Accounts', 'Projects', 'Tasks', 'Fields', 'Collaboration', 'Files',
        'Notifications', 'Search', 'Import', 'Export', 'Billing', 'Localization', 'Realtime',
        // M7.6 (ADR-0020): personal API keys (later: outgoing webhooks, ADR-0021).
        'Api',
    ]);
});

foreach ($modules as $module) {
    $provider = "App\\Modules\\{$module}\\Providers\\{$module}ServiceProvider";

    it("boots the {$module} module provider", function () use ($provider, $module, $root) {
        expect(class_exists($provider))->toBeTrue("{$provider} missing")
            ->and(is_subclass_of($provider, ServiceProvider::class))->toBeTrue()
            ->and(config('venttask.modules'))->toContain($provider)
            ->and(app()->getProvider($provider))->toBeInstanceOf($provider)
            ->and(file_exists("{$root}/{$module}/README.md"))->toBeTrue("{$module}/README.md missing");

        foreach (['Domain', 'Application', 'Http', 'Infrastructure', 'Database', 'Providers', 'Tests'] as $layer) {
            expect(is_dir("{$root}/{$module}/{$layer}"))->toBeTrue("{$module}/{$layer} missing");
        }
    });
}

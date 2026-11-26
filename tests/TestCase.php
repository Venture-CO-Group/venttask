<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        // A cached config ignores phpunit.xml's env and would point the suite at the dev database.
        if ($app->configurationIsCached()) {
            throw new RuntimeException('Config is cached (bootstrap/cache/config.php). Run `php artisan config:clear` before testing.');
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Page renders must not depend on a built asset manifest (CI runs tests without `vite build`).
        $this->withoutVite();
    }
}

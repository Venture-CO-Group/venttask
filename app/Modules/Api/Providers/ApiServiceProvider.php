<?php

declare(strict_types=1);

namespace App\Modules\Api\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * The Api module (ADR-0020 API keys, ADR-0021 outgoing webhooks). Each capability has a provider of its
 * own; this one only registers them.
 */
class ApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->register(WebhooksServiceProvider::class); // M7.7 (ADR-0021)
    }
}

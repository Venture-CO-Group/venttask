<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Providers;

use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Notifications\Infrastructure\NullMailer;
use Illuminate\Support\Arr;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class NotificationsServiceProvider extends ServiceProvider
{
    /** Laravel transports that may exist; every network transport is ventMail's job. */
    private const ALLOWED_LARAVEL_MAILERS = ['log', 'array'];

    public function register(): void
    {
        $this->lockLaravelMailStack();

        $this->app->singleton(Mailer::class, function (): Mailer {
            return match (config('venttask.drivers.mailer')) {
                'null' => new NullMailer,
                default => throw new RuntimeException('Unknown mailer driver: '.config('venttask.drivers.mailer')),
            };
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }

    /**
     * Laravel 12 merges its default network mailers back into config('mail.mailers').
     * Strip them so no code path can open a mail server connection (CLAUDE.md rule 3, ventMail).
     */
    private function lockLaravelMailStack(): void
    {
        /** @var array<string, mixed> $mailers */
        $mailers = config('mail.mailers', []);

        config(['mail.mailers' => Arr::only($mailers, self::ALLOWED_LARAVEL_MAILERS)]);

        if (! in_array(config('mail.default'), self::ALLOWED_LARAVEL_MAILERS, true)) {
            config(['mail.default' => 'log']);
        }
    }
}

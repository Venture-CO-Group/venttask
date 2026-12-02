<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Api\Domain\Events\WebhookEndpointDisabled;
use App\Modules\Collaboration\Domain\Events\CommentChanged;
use App\Modules\Collaboration\Domain\Events\ProjectDocChanged;
use App\Modules\Collaboration\Domain\Events\ProjectPostChanged;
use App\Modules\Export\Domain\Events\ExportFinished;
use App\Modules\Files\Domain\Events\FileChanged;
use App\Modules\Import\Domain\Events\ImportProgressed;
use App\Modules\Notifications\Application\Actions\ForgetErasedNotifications;
use App\Modules\Notifications\Application\Actions\ForgetSignedOutDevices;
use App\Modules\Notifications\Application\Actions\NotifyOnAutomation;
use App\Modules\Notifications\Application\Actions\NotifyOnComment;
use App\Modules\Notifications\Application\Actions\NotifyOnDocMention;
use App\Modules\Notifications\Application\Actions\NotifyOnExport;
use App\Modules\Notifications\Application\Actions\NotifyOnFormSubmission;
use App\Modules\Notifications\Application\Actions\NotifyOnImport;
use App\Modules\Notifications\Application\Actions\NotifyOnInfectedFile;
use App\Modules\Notifications\Application\Actions\NotifyOnProjectPost;
use App\Modules\Notifications\Application\Actions\NotifyOnStatusUpdate;
use App\Modules\Notifications\Application\Actions\NotifyOnTaskChange;
use App\Modules\Notifications\Application\Actions\NotifyOnWebhookDisabled;
use App\Modules\Notifications\Application\Actions\SendPushes;
use App\Modules\Notifications\Application\Queries\NotificationData;
use App\Modules\Notifications\Console\NotifyDueTasksCommand;
use App\Modules\Notifications\Console\PruneNotificationsCommand;
use App\Modules\Notifications\Console\SendEmailsCommand;
use App\Modules\Notifications\Console\SendPushesCommand;
use App\Modules\Notifications\Console\SendRemindersCommand;
use App\Modules\Notifications\Console\SendStatusRemindersCommand;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Notifications\Domain\Contracts\PushSender;
use App\Modules\Notifications\Domain\Events\ReminderFired;
use App\Modules\Notifications\Infrastructure\NullMailer;
use App\Modules\Notifications\Infrastructure\NullPushSender;
use App\Modules\Notifications\Infrastructure\VapidPushSender;
use App\Modules\Notifications\Infrastructure\VentMailMailer;
use App\Modules\Projects\Domain\Events\ProjectStatusPosted;
use App\Modules\Tasks\Domain\Events\AutomationNoticed;
use App\Modules\Tasks\Domain\Events\AutomationPaused;
use App\Modules\Tasks\Domain\Events\FormSubmitted;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class NotificationsServiceProvider extends ServiceProvider
{
    /** Laravel transports that may exist; every network transport is ventMail's job. */
    private const ALLOWED_LARAVEL_MAILERS = ['log', 'array'];

    public function register(): void
    {
        // spec 18 (H33): this module's share of the personal data export.
        $this->app->tag([NotificationData::class], 'personal-data');
        $this->lockLaravelMailStack();

        $this->app->singleton(Mailer::class, function (): Mailer {
            return match (config('venttask.drivers.mailer')) {
                'null' => new NullMailer,
                'ventmail' => new VentMailMailer(
                    $this->app->make(Factory::class),
                    (string) config('venttask.ventmail.base_url'),
                    (string) config('venttask.ventmail.api_key'),
                    (string) config('venttask.ventmail.from'),
                ),
                default => throw new RuntimeException('Unknown mailer driver: '.config('venttask.drivers.mailer')),
            };
        });

        // M6.7 E5: browser push — the live sender only behind WEB_PUSH_LIVE (HUMAN-QUEUE H39).
        $this->app->singleton(PushSender::class, function (): PushSender {
            return match (config('venttask.drivers.push')) {
                'null' => new NullPushSender,
                'vapid' => new VapidPushSender(
                    $this->app->make(Factory::class),
                    (string) config('venttask.web_push.public_key'),
                    (string) base64_decode((string) config('venttask.web_push.private_key'), true),
                    (string) config('venttask.web_push.subject'),
                    array_values((array) config('venttask.web_push.hosts')),
                ),
                default => throw new RuntimeException('Unknown push driver: '.config('venttask.drivers.push')),
            };
        });
    }

    public function boot(): void
    {
        // spec 18 (H33): an account erased in ventSSO.
        Event::listen(AccountErased::class, [ForgetErasedNotifications::class, 'handle']);
        // M6.7 E5: signing out unsubscribes this session's browsers.
        Event::listen(Logout::class, [ForgetSignedOutDevices::class, 'handle']);
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([SendPushesCommand::class, NotifyDueTasksCommand::class, SendRemindersCommand::class, SendStatusRemindersCommand::class, SendEmailsCommand::class, PruneNotificationsCommand::class]);
        }
        // Outbox consumers (durable, once per event): who hears about what.
        Event::listen(TaskChanged::class, [NotifyOnTaskChange::class, 'handle']);
        Event::listen(CommentChanged::class, [NotifyOnComment::class, 'handle']);
        Event::listen(FileChanged::class, [NotifyOnInfectedFile::class, 'handle']);
        Event::listen(ImportProgressed::class, [NotifyOnImport::class, 'handle']);
        Event::listen(ExportFinished::class, [NotifyOnExport::class, 'handle']);
        // M7.7 (ADR-0021): a webhook endpoint switched off automatically.
        Event::listen(WebhookEndpointDisabled::class, [NotifyOnWebhookDisabled::class, 'handle']);
        // M7.8 (ADR-0022): a paused automation rule, and a rule's "Notify" action.
        Event::listen(AutomationPaused::class, [NotifyOnAutomation::class, 'paused']);
        Event::listen(AutomationNoticed::class, [NotifyOnAutomation::class, 'noticed']);
        Event::listen(ProjectStatusPosted::class, [NotifyOnStatusUpdate::class, 'handle']);
        Event::listen(ProjectPostChanged::class, [NotifyOnProjectPost::class, 'handle']); // M6.6 E1
        Event::listen(ProjectDocChanged::class, [NotifyOnDocMention::class, 'handle']); // M6.13 (H57 4)
        Event::listen(FormSubmitted::class, [NotifyOnFormSubmission::class, 'handle']); // M6.6 E3
        Event::listen(ReminderFired::class, [SendPushes::class, 'handle']); // M6.7 E5: the reminder's push at once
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

<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Platform\Domain\Events\OutboxRecorded;
use App\Modules\Realtime\Application\Actions\BroadcastChange;
use App\Modules\Realtime\Application\Actions\ForgetErasedCrdtAuthors;
use App\Modules\Realtime\Application\Actions\ResetCrdtOnChange;
use App\Modules\Realtime\Application\Actions\RevokeCrdtAccess;
use App\Modules\Realtime\Console\PruneCrdtCommand;
use App\Modules\Realtime\Domain\Contracts\PresenceDirectory;
use App\Modules\Realtime\Infrastructure\Channels\CrdtChannel;
use App\Modules\Realtime\Infrastructure\Channels\ProjectChannel;
use App\Modules\Realtime\Infrastructure\Channels\UserChannel;
use App\Modules\Realtime\Infrastructure\NullPresenceDirectory;
use App\Modules\Realtime\Infrastructure\ReverbPresenceDirectory;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\Events\MemberRoleChanged;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class RealtimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // M7.11: who is on a CRDT presence channel (Reverb's HTTP API); Null without Reverb (tests).
        $this->app->singleton(PresenceDirectory::class, fn ($app) => in_array(config('broadcasting.default'), ['reverb', 'pusher'], true)
            ? $app->make(ReverbPresenceDirectory::class)
            : new NullPresenceDirectory);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([PruneCrdtCommand::class]);
        }

        // POST /broadcasting/auth: signed in, CSRF-checked like any other write.
        Broadcast::routes(['middleware' => ['web', 'auth', 'throttle:120,1,broadcast-auth']]);
        self::channels();

        Event::listen(OutboxRecorded::class, [BroadcastChange::class, 'handle']);
        Event::listen(OutboxRecorded::class, [ResetCrdtOnChange::class, 'handle']); // M7.10 (ADR-0024)
        // M7.11: whoever lost access to a description edited together hears it (crdt.revoked).
        Event::listen(OutboxRecorded::class, [RevokeCrdtAccess::class, 'handle']);
        Event::listen(MemberLeft::class, [RevokeCrdtAccess::class, 'memberLeft']);
        Event::listen(MemberRoleChanged::class, [RevokeCrdtAccess::class, 'roleChanged']);
        Event::listen(AccountErased::class, [ForgetErasedCrdtAuthors::class, 'handle']); // spec 18
    }

    /** The channels and who may join them (on the current broadcaster). */
    public static function channels(): void
    {
        Broadcast::channel('project.{workspaceId}.{projectId}', ProjectChannel::class);
        Broadcast::channel('user.{sub}', UserChannel::class);
        // M7.10 (ADR-0024): private (the thin signal) and presence (who is editing + awareness whispers).
        Broadcast::channel('crdt.{workspaceId}.{subject}.{subjectId}', CrdtChannel::class);
    }
}

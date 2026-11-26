<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Providers;

use App\Modules\Platform\Domain\Events\OutboxRecorded;
use App\Modules\Realtime\Application\Actions\BroadcastChange;
use App\Modules\Realtime\Infrastructure\Channels\ProjectChannel;
use App\Modules\Realtime\Infrastructure\Channels\UserChannel;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class RealtimeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        // POST /broadcasting/auth: signed in, CSRF-checked like any other write.
        Broadcast::routes(['middleware' => ['web', 'auth', 'throttle:120,1,broadcast-auth']]);
        self::channels();

        Event::listen(OutboxRecorded::class, [BroadcastChange::class, 'handle']);
    }

    /** The channels and who may join them (on the current broadcaster). */
    public static function channels(): void
    {
        Broadcast::channel('project.{workspaceId}.{projectId}', ProjectChannel::class);
        Broadcast::channel('user.{sub}', UserChannel::class);
    }
}

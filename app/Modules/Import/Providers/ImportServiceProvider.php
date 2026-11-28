<?php

declare(strict_types=1);

namespace App\Modules\Import\Providers;

use App\Modules\Import\Application\Actions\AssignOnJoin;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class ImportServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        Event::listen(MemberJoined::class, AssignOnJoin::class);

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
    }
}

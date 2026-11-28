<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Providers;

use App\Modules\Collaboration\Console\PurgeDeletedCommentsCommand;
use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Collaboration\Domain\Contracts\CommentImports;
use App\Modules\Collaboration\Infrastructure\DatabaseActivityLog;
use App\Modules\Collaboration\Infrastructure\DatabaseCommentImports;
use Illuminate\Support\ServiceProvider;

class CollaborationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CommentImports::class, DatabaseCommentImports::class);
        $this->app->bind(ActivityLog::class, DatabaseActivityLog::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([PurgeDeletedCommentsCommand::class]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Projects\Providers;

use App\Modules\Projects\Domain\Contracts\ProjectImports;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Infrastructure\DatabaseProjectImports;
use App\Modules\Projects\Infrastructure\DatabaseProjectMemberships;
use App\Modules\Projects\Infrastructure\VisibleProjectsScope;
use Illuminate\Support\ServiceProvider;

class ProjectsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ProjectMemberships::class, DatabaseProjectMemberships::class);
        $this->app->bind(ProjectImports::class, DatabaseProjectImports::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        Project::addGlobalScope('visible', new VisibleProjectsScope);

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
    }
}

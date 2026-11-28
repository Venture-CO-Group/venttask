<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Providers;

use App\Modules\Projects\Domain\Contracts\SectionContents;
use App\Modules\Projects\Domain\Contracts\TemplateTaskWriter;
use App\Modules\Tasks\Console\PurgeTrashCommand;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tasks\Domain\Contracts\MemberHandover;
use App\Modules\Tasks\Domain\Contracts\TaskImports;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Infrastructure\DatabaseFollowers;
use App\Modules\Tasks\Infrastructure\DatabaseMemberHandover;
use App\Modules\Tasks\Infrastructure\DatabaseTaskImports;
use App\Modules\Tasks\Infrastructure\TemplateTasks;
use App\Modules\Tasks\Infrastructure\VisibleTasksScope;
use Illuminate\Support\ServiceProvider;

class TasksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TemplateTaskWriter::class, TemplateTasks::class);
        $this->app->bind(SectionContents::class, TemplateTasks::class);
        $this->app->bind(Followers::class, DatabaseFollowers::class);
        $this->app->bind(MemberHandover::class, DatabaseMemberHandover::class);
        $this->app->bind(TaskImports::class, DatabaseTaskImports::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        Task::addGlobalScope('visible', new VisibleTasksScope);

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([PurgeTrashCommand::class]);
        }
    }
}

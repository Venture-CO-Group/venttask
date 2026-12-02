<?php

declare(strict_types=1);

namespace App\Modules\Projects\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Projects\Application\Actions\ForgetErasedSavedViews;
use App\Modules\Projects\Application\Actions\ForgetErasedTemplates;
use App\Modules\Projects\Application\Actions\ScrubErasedFromFilters;
use App\Modules\Projects\Application\Queries\StatusUpdateData;
use App\Modules\Projects\Domain\Contracts\AssistantProjectWrites;
use App\Modules\Projects\Domain\Contracts\ProjectImports;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Projects\Infrastructure\ActionAssistantProjectWrites;
use App\Modules\Projects\Infrastructure\DatabaseProjectImports;
use App\Modules\Projects\Infrastructure\DatabaseProjectMemberships;
use App\Modules\Projects\Infrastructure\VisibleProjectsScope;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class ProjectsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ProjectMemberships::class, DatabaseProjectMemberships::class);
        $this->app->bind(ProjectImports::class, DatabaseProjectImports::class);
        // M6.9: the AI assistant's Apply, through the same Actions a person uses.
        $this->app->bind(AssistantProjectWrites::class, ActionAssistantProjectWrites::class);
        // spec 18 (H33): the person's status updates in the personal data export.
        $this->app->tag([StatusUpdateData::class], 'personal-data');
    }

    public function boot(): void
    {
        // spec 18 (H33): an account erased in ventSSO.
        Event::listen(AccountErased::class, [ScrubErasedFromFilters::class, 'handle']);
        Event::listen(AccountErased::class, [ForgetErasedTemplates::class, 'handle']); // M6.13 (H19)
        Event::listen(AccountErased::class, [ForgetErasedSavedViews::class, 'handle']); // M7.3
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        Project::addGlobalScope('visible', new VisibleProjectsScope);

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
    }
}

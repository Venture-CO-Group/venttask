<?php

declare(strict_types=1);

namespace App\Modules\Fields\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Fields\Application\Actions\ForgetErasedFieldValues;
use App\Modules\Fields\Domain\Contracts\AutomationFieldWrites;
use App\Modules\Fields\Domain\Contracts\FieldImports;
use App\Modules\Fields\Domain\Contracts\TaskCopies;
use App\Modules\Fields\Domain\Contracts\TemplateFields;
use App\Modules\Fields\Domain\Contracts\WorkspaceCopies;
use App\Modules\Fields\Infrastructure\ActionAutomationFieldWrites;
use App\Modules\Fields\Infrastructure\DatabaseFieldImports;
use App\Modules\Fields\Infrastructure\DatabaseTaskCopies;
use App\Modules\Fields\Infrastructure\DatabaseTemplateFields;
use App\Modules\Fields\Infrastructure\DatabaseWorkspaceCopies;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class FieldsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(FieldImports::class, DatabaseFieldImports::class);
        $this->app->bind(TaskCopies::class, DatabaseTaskCopies::class);
        $this->app->bind(TemplateFields::class, DatabaseTemplateFields::class);
        // M7.13 (ADR-0026): labels and values into another workspace, by name.
        $this->app->bind(WorkspaceCopies::class, DatabaseWorkspaceCopies::class);
        // M7.8 (ADR-0022): automation rules add labels and set fields through this module's Actions.
        $this->app->bind(AutomationFieldWrites::class, ActionAutomationFieldWrites::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        Event::listen(AccountErased::class, [ForgetErasedFieldValues::class, 'handle']); // M6.13 (H19)
        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
    }
}

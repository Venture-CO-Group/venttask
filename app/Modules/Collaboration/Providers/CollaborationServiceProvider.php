<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Collaboration\Application\Actions\ForgetErasedReactions;
use App\Modules\Collaboration\Application\Actions\RelabelErasedMentions;
use App\Modules\Collaboration\Application\Queries\CommentData;
use App\Modules\Collaboration\Console\PruneActivitiesCommand;
use App\Modules\Collaboration\Console\PurgeDeletedCommentsCommand;
use App\Modules\Collaboration\Console\PurgeDeletedDocsCommand;
use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Collaboration\Domain\Contracts\AssistantComments;
use App\Modules\Collaboration\Domain\Contracts\AutomationComments;
use App\Modules\Collaboration\Domain\Contracts\CommentCopies;
use App\Modules\Collaboration\Domain\Contracts\CommentImports;
use App\Modules\Collaboration\Infrastructure\ActionAssistantComments;
use App\Modules\Collaboration\Infrastructure\ActionAutomationComments;
use App\Modules\Collaboration\Infrastructure\DatabaseActivityLog;
use App\Modules\Collaboration\Infrastructure\DatabaseCommentCopies;
use App\Modules\Collaboration\Infrastructure\DatabaseCommentImports;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class CollaborationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // spec 18 (H33): this module's share of the personal data export.
        $this->app->tag([CommentData::class], 'personal-data');
        $this->app->bind(CommentImports::class, DatabaseCommentImports::class);
        $this->app->bind(AssistantComments::class, ActionAssistantComments::class);
        $this->app->bind(CommentCopies::class, DatabaseCommentCopies::class);
        $this->app->bind(ActivityLog::class, DatabaseActivityLog::class);
        // M7.8 (ADR-0022): an automation rule's "Add comment", through Comments::post.
        $this->app->bind(AutomationComments::class, ActionAutomationComments::class);
    }

    public function boot(): void
    {
        Event::listen(AccountErased::class, [RelabelErasedMentions::class, 'handle']); // spec 18 (H33)
        Event::listen(AccountErased::class, [ForgetErasedReactions::class, 'handle']); // M6.13 (H19)
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([PurgeDeletedCommentsCommand::class, PurgeDeletedDocsCommand::class, PruneActivitiesCommand::class]);
        }
    }
}

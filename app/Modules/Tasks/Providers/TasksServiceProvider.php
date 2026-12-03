<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Platform\Domain\Contracts\EventSubscriptions;
use App\Modules\Platform\Domain\Events\OutboxRecorded;
use App\Modules\Projects\Domain\Contracts\SectionContents;
use App\Modules\Projects\Domain\Contracts\TemplateTaskWriter;
use App\Modules\Projects\Domain\Events\ProjectMadePrivate;
use App\Modules\Tasks\Application\Actions\ForgetErasedAssignments;
use App\Modules\Tasks\Application\Actions\ForgetErasedAssistantRequests;
use App\Modules\Tasks\Application\Actions\ForgetErasedClaudeLinks;
use App\Modules\Tasks\Application\Actions\ForgetErasedIntegrations;
use App\Modules\Tasks\Application\Actions\ForgetErasedMyDay;
use App\Modules\Tasks\Application\Actions\ForgetErasedPublicBoardLinks;
use App\Modules\Tasks\Application\Actions\ForgetErasedReminders;
use App\Modules\Tasks\Application\Actions\ManagePublicBoardLinks;
use App\Modules\Tasks\Application\Actions\PauseAutomationsOfCreator;
use App\Modules\Tasks\Application\Actions\QueueAutomations;
use App\Modules\Tasks\Application\Actions\RelabelErasedInDescriptions;
use App\Modules\Tasks\Application\Queries\Dashboard;
use App\Modules\Tasks\Application\Queries\IntegrationData;
use App\Modules\Tasks\Application\Queries\TaskData;
use App\Modules\Tasks\Console\AutomationsDueCommand;
use App\Modules\Tasks\Console\CheckAssigneesCommand;
use App\Modules\Tasks\Console\PruneAssistantRequestsCommand;
use App\Modules\Tasks\Console\PruneAutomationRunsCommand;
use App\Modules\Tasks\Console\PruneFormSubmissionsCommand;
use App\Modules\Tasks\Console\PrunePublicBoardLinksCommand;
use App\Modules\Tasks\Console\PurgeTrashCommand;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;
use App\Modules\Tasks\Domain\Contracts\CrdtDescriptions;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tasks\Domain\Contracts\InboundMail;
use App\Modules\Tasks\Domain\Contracts\LoggedTime;
use App\Modules\Tasks\Domain\Contracts\MemberHandover;
use App\Modules\Tasks\Domain\Contracts\ReminderLedger;
use App\Modules\Tasks\Domain\Contracts\SubtaskWriter;
use App\Modules\Tasks\Domain\Contracts\TaskImports;
use App\Modules\Tasks\Domain\Contracts\TaskLinks;
use App\Modules\Tasks\Domain\Contracts\TaskVersions;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tasks\Infrastructure\ActionSubtaskWriter;
use App\Modules\Tasks\Infrastructure\Assistant\AnthropicClaudeAssistant;
use App\Modules\Tasks\Infrastructure\Assistant\NullClaudeAssistant;
use App\Modules\Tasks\Infrastructure\DatabaseCrdtDescriptions;
use App\Modules\Tasks\Infrastructure\DatabaseFollowers;
use App\Modules\Tasks\Infrastructure\DatabaseLoggedTime;
use App\Modules\Tasks\Infrastructure\DatabaseMemberHandover;
use App\Modules\Tasks\Infrastructure\DatabaseReminderLedger;
use App\Modules\Tasks\Infrastructure\DatabaseTaskImports;
use App\Modules\Tasks\Infrastructure\DatabaseTaskLinks;
use App\Modules\Tasks\Infrastructure\DatabaseTaskVersions;
use App\Modules\Tasks\Infrastructure\NullInboundMail;
use App\Modules\Tasks\Infrastructure\TemplateTasks;
use App\Modules\Tasks\Infrastructure\VentMailInboundMail;
use App\Modules\Tasks\Infrastructure\VisibleTasksScope;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class TasksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // spec 18 (H33): this module's share of the personal data export.
        $this->app->tag([TaskData::class, IntegrationData::class], 'personal-data');
        $this->app->bind(TemplateTaskWriter::class, TemplateTasks::class);
        $this->app->bind(SectionContents::class, TemplateTasks::class);
        $this->app->bind(Followers::class, DatabaseFollowers::class);
        $this->app->bind(TaskLinks::class, DatabaseTaskLinks::class);
        $this->app->bind(MemberHandover::class, DatabaseMemberHandover::class);
        $this->app->bind(TaskImports::class, DatabaseTaskImports::class);
        $this->app->bind(ReminderLedger::class, DatabaseReminderLedger::class);
        // M6.3 N9 / M6.4 T5: the Dashboard's time cards read the time entries.
        $this->app->bind(LoggedTime::class, DatabaseLoggedTime::class);
        $this->app->bind(TaskVersions::class, DatabaseTaskVersions::class);
        $this->app->bind(CrdtDescriptions::class, DatabaseCrdtDescriptions::class); // M7.10
        $this->app->bind(SubtaskWriter::class, ActionSubtaskWriter::class); // M6.6 E4
        // M6.8 I2: e-mail to task through ventMail's inbound routing (VENTMAIL_INBOUND_LIVE, H40); Null until then.
        // M6.9: the AI assistant's model — Null until CLAUDE_LIVE (HUMAN-QUEUE H44).
        $this->app->bind(ClaudeAssistant::class, fn ($app) => config('venttask.drivers.assistant') === 'claude' ? $app->make(AnthropicClaudeAssistant::class) : new NullClaudeAssistant);
        $this->app->bind(InboundMail::class, fn () => config('venttask.drivers.inbound_mail') === 'ventmail' ? new VentMailInboundMail : new NullInboundMail);
    }

    public function boot(): void
    {
        Event::listen(AccountErased::class, [RelabelErasedInDescriptions::class, 'handle']); // spec 18 (H33)
        // spec 18 (H33): an account erased in ventSSO.
        Event::listen(AccountErased::class, [ForgetErasedMyDay::class, 'handle']);
        Event::listen(AccountErased::class, [ForgetErasedReminders::class, 'handle']); // M6.2 T8
        Event::listen(AccountErased::class, [ForgetErasedIntegrations::class, 'handle']); // M6.8 I1 / I2
        Event::listen(AccountErased::class, [ForgetErasedAssistantRequests::class, 'handle']); // M6.9, final review S8
        Event::listen(AccountErased::class, [ForgetErasedAssignments::class, 'handle']); // M6.13 (H19)
        Event::listen(AccountErased::class, [ForgetErasedClaudeLinks::class, 'handle']); // M7.14
        Event::listen(AccountErased::class, [ForgetErasedPublicBoardLinks::class, 'handle']); // M7 closing
        // M7.9 (owner, 2026-12-02): a project made private loses its public board link at once, in the same transaction.
        Event::listen(ProjectMadePrivate::class, [ManagePublicBoardLinks::class, 'revokeForPrivateProject']);
        // M7.8 (ADR-0022): automation rules run from the outbox (once per event, never an import's) and
        // pause when their creator leaves or is erased.
        QueueAutomations::subscribe($this->app->make(EventSubscriptions::class));
        Event::listen(MemberLeft::class, [PauseAutomationsOfCreator::class, 'left']);
        Event::listen(AccountErased::class, [PauseAutomationsOfCreator::class, 'erased']);
        // M6.3 N9: a committed task change makes the workspace's cached Dashboards stale.
        Event::listen(OutboxRecorded::class, function (OutboxRecorded $recorded): void {
            if ($recorded->event instanceof TaskChanged) {
                app(Dashboard::class)->invalidate($recorded->event->workspaceId);
            }
        });
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        Task::addGlobalScope('visible', new VisibleTasksScope);

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([PurgeTrashCommand::class, CheckAssigneesCommand::class, PruneFormSubmissionsCommand::class, PruneAssistantRequestsCommand::class, PrunePublicBoardLinksCommand::class, AutomationsDueCommand::class, PruneAutomationRunsCommand::class]);
        }
    }
}

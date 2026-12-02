<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Tenancy\Application\Actions\ForgetErasedMember;
use App\Modules\Tenancy\Application\Queries\MembershipData;
use App\Modules\Tenancy\Console\CheckGoogleAccessCommand;
use App\Modules\Tenancy\Console\PurgeDeletedWorkspacesCommand;
use App\Modules\Tenancy\Console\PurgeWorkspaceNowCommand;
use App\Modules\Tenancy\Database\Rls;
use App\Modules\Tenancy\Domain\Contracts\MemberInvitations;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Http\Middleware\ScopeToMyWorkspaces;
use App\Modules\Tenancy\Http\Middleware\ScopeToWorkspace;
use App\Modules\Tenancy\Http\Middleware\ScopeToWorkspaceInPhases;
use App\Modules\Tenancy\Infrastructure\ActionMemberInvitations;
use App\Modules\Tenancy\Infrastructure\DirectoryMembershipMirror;
use App\Modules\Tenancy\Infrastructure\PostgresWorkspaceScope;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // spec 18 (H33): this module's share of the personal data export.
        $this->app->tag([MembershipData::class], 'personal-data');
        $this->app->bind(MemberInvitations::class, ActionMemberInvitations::class);
        $this->app->bind(WorkspaceScope::class, fn ($app): WorkspaceScope => new PostgresWorkspaceScope($app['db']->connection()));
        $this->app->bind(MembershipMirror::class, DirectoryMembershipMirror::class);
    }

    public function boot(): void
    {
        // spec 18 (H33): an account erased in ventSSO.
        Event::listen(AccountErased::class, [ForgetErasedMember::class, 'handle']);
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        // Aliases let other modules' routes use the scopes without importing Tenancy\Http.
        $this->app['router']->aliasMiddleware('workspace.scoped', ScopeToWorkspace::class);
        $this->app['router']->aliasMiddleware('workspace.personal', ScopeToMyWorkspaces::class);
        // ADR-0026: the one two-workspace action runs its scopes itself (allowlisted route names only).
        $this->app['router']->aliasMiddleware('workspace.phased', ScopeToWorkspaceInPhases::class);

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([CheckGoogleAccessCommand::class, PurgeDeletedWorkspacesCommand::class, PurgeWorkspaceNowCommand::class]);
        }

        /*
         * Schema::workspaceTable('projects', fn (Blueprint $t) => …): the only way to create a
         * tenant table — workspace_id + FK + index + the RLS policy (ADR-0002).
         */
        Builder::macro('workspaceTable', function (string $table, Closure $callback): void {
            /** @var Builder $this */
            $this->create($table, function (Blueprint $blueprint) use ($callback): void {
                $blueprint->foreignUlid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
                $blueprint->index('workspace_id');
                $callback($blueprint);
            });

            Rls::enable($this->getConnection(), $table);
        });
    }
}

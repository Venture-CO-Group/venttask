<?php

declare(strict_types=1);

namespace App\Modules\Search\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Collaboration\Domain\Events\CommentChanged;
use App\Modules\Collaboration\Domain\Events\ProjectDocChanged;
use App\Modules\Collaboration\Domain\Events\ProjectPostChanged;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Search\Application\Actions\ForgetErasedRecents;
use App\Modules\Search\Application\Actions\IndexOnChange;
use App\Modules\Search\Console\ReindexCommand;
use App\Modules\Search\Domain\Contracts\SearchIndex;
use App\Modules\Search\Infrastructure\MeilisearchIndex;
use App\Modules\Search\Infrastructure\NullSearchIndex;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Meilisearch\Client;

class SearchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SearchIndex::class, function (): SearchIndex {
            if (config('scout.driver') !== 'meilisearch') {
                return new NullSearchIndex;
            }
            $host = (string) config('scout.meilisearch.host');

            return new MeilisearchIndex(new Client($host, (string) config('scout.meilisearch.key')), $host, (string) config('venttask.search.prefix'), $this->app->make(Repository::class));
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([ReindexCommand::class]);
        }
        // Typing in ⌘K asks often; one person, one minute.
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(240)->by('search:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Outbox consumer (durable, once per event): keep the index in step with the database.
        Event::listen(TaskChanged::class, [IndexOnChange::class, 'handle']);
        // spec 18 (H33): an erased account's recently opened items.
        Event::listen(AccountErased::class, [ForgetErasedRecents::class, 'handle']);
        Event::listen(ProjectChanged::class, [IndexOnChange::class, 'handle']);
        Event::listen(CommentChanged::class, [IndexOnChange::class, 'handle']);
        Event::listen(ProjectDocChanged::class, [IndexOnChange::class, 'handle']);
        Event::listen(ProjectPostChanged::class, [IndexOnChange::class, 'handle']);
    }
}

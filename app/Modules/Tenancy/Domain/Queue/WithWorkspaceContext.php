<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Queue;

use App\Modules\Tenancy\Domain\Contracts\WorkspaceAware;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\MissingWorkspaceContext;
use Closure;

/** Job middleware: the job runs inside the WorkspaceContext it was dispatched with, or not at all. */
final class WithWorkspaceContext
{
    public function handle(object $job, Closure $next): mixed
    {
        $context = $job instanceof WorkspaceAware ? $job->workspaceContext() : null;

        if ($context === null) {
            throw MissingWorkspaceContext::forJob($job);
        }

        return app(WorkspaceScope::class)->run($context, fn () => $next($job));
    }
}

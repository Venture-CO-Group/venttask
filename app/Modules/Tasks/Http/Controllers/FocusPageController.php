<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Accounts\Application\Queries\FocusSession;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use Inertia\Inertia;
use Inertia\Response;

/**
 * M6.4 U7 (Figma 142:22586): focus mode — today's tasks of this workspace in one column, nothing
 * else on the page; the Pomodoro picks up where it was (its state and the server's clock).
 */
final class FocusPageController
{
    public function __invoke(WorkspaceContext $context, WorkspaceSummary $summary, FocusSession $sessions): Response
    {
        return Inertia::render('Focus', [
            'workspace' => $summary->handle($context) ?? abort(404),
            'session' => $sessions->of($context->sub),
            'now' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
        ]);
    }
}

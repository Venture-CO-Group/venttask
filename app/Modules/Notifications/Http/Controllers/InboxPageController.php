<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Inertia\Inertia;
use Inertia\Response;

/** The Inbox page, inside the workspace's shell (its settings are in the settings modal, M6.1). */
final class InboxPageController
{
    public function inbox(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        return Inertia::render('Inbox', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }
}

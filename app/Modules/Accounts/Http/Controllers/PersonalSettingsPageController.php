<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Inertia\Inertia;
use Inertia\Response;

/**
 * /w/{slug}/settings/{tab} (M6.1, Figma 135:15751): a deep link into the settings modal — profile,
 * appearance, notifications, out of office, shortcuts, integrations, my data — inside the workspace
 * it was opened from. Opened from the app, the modal only changes the URL (no visit).
 */
final class PersonalSettingsPageController
{
    public const TABS = ['profile', 'appearance', 'notifications', 'out-of-office', 'shortcuts', 'integrations', 'my-data'];

    public function __invoke(WorkspaceContext $context, WorkspaceSummary $summary, string $slug, string $tab): Response
    {
        return Inertia::render('Settings/Personal', [
            'workspace' => $summary->handle($context) ?? abort(404),
            'tab' => $tab,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Inertia\Inertia;
use Inertia\Response;

/** /w/{slug}/settings/account — my data: the export, and where to delete the account (ventSSO). */
final class AccountPageController
{
    public function __invoke(WorkspaceContext $context, WorkspaceSummary $summary): Response
    {
        return Inertia::render('Settings/Account', [
            'workspace' => $summary->handle($context) ?? abort(404),
            'ssoPrivacyUrl' => rtrim((string) config('services.ventsso.base_url'), '/').'/account/privacy',
        ]);
    }
}

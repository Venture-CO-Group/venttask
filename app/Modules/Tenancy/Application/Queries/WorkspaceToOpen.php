<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Accounts\Application\Queries\AccountSettings;

/** Spec 5.5: sign-in opens the last used workspace, else the first; null = none yet. */
final class WorkspaceToOpen
{
    public function __construct(
        private readonly MyWorkspaces $workspaces,
        private readonly AccountSettings $settings,
    ) {}

    /** @return array{id: string, slug: string, name: string, role: string}|null */
    public function handle(string $sub): ?array
    {
        $mine = $this->workspaces->handle($sub);
        if ($mine === []) {
            return null;
        }

        $lastId = $this->settings->lastWorkspaceId($sub);

        return collect($mine)->firstWhere('id', $lastId) ?? $mine[0];
    }
}

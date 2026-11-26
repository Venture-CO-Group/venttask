<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;

/**
 * The workspace switcher's list on every page. A workspace-scoped request only sees its own
 * workspace, so this runs MyWorkspaces in a nested personal scope (the account's memberships, as
 * the server computes them) and the scope restores the outer one afterwards.
 */
final class ShellWorkspaces
{
    public function __construct(
        private readonly WorkspaceScope $scope,
        private readonly WorkspaceContextResolver $resolver,
        private readonly MyWorkspaces $workspaces,
    ) {}

    /** @return list<array{id: string, slug: string, name: string, role: string}> */
    public function handle(string $sub): array
    {
        return $this->scope->run($this->resolver->personal($sub), fn (): array => $this->workspaces->handle($sub));
    }
}

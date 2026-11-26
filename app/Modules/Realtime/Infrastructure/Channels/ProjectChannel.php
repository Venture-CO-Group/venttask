<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Infrastructure\Channels;

use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * project.{workspaceId}.{projectId}, private and presence (ADR-0012): only someone who may see the
 * project — membership computed on the server, then the project's own visibility (ADR-0003) in
 * that workspace's scope. For presence it hands out who is there: sub and name, nothing more.
 */
final class ProjectChannel
{
    private const ULID = '/^[0-9A-HJKMNP-TV-Z]{26}$/'; // upper case: the names messages go to

    public function __construct(
        private readonly AsMember $member,
        private readonly ProjectAccess $projects,
    ) {}

    /** @return array{sub: string, name: string}|false */
    public function join(Authenticatable $user, string $workspaceId, string $projectId): array|false
    {
        if (preg_match(self::ULID, $workspaceId) !== 1 || preg_match(self::ULID, $projectId) !== 1) {
            return false;
        }
        $sub = (string) $user->getAuthIdentifier();
        $visible = $this->member->run($sub, $workspaceId, fn (WorkspaceContext $context): bool => $this->projects->roleFor($context, $projectId) !== null);

        return $visible === true ? ['sub' => $sub, 'name' => (string) ($user->getAttribute('name') ?? '')] : false;
    }
}

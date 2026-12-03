<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Tenancy\Application\Actions\Invitations;

/**
 * spec 12 step 1 (Figma 119:8896): the invitations waiting for me, as the create page lists them —
 * only pending ones (an expired invitation is no way in), with the inviter's display name.
 */
final class WaitingInvitations
{
    public function __construct(private readonly Invitations $invitations, private readonly ProfileNames $names) {}

    /** @return list<array{id: string, workspace: string, invited_by: string, role: string}> */
    public function handle(string $sub): array
    {
        $pending = array_values(array_filter($this->invitations->mine($sub), fn (array $i): bool => $i['state'] === 'pending'));
        $inviters = $this->names->of(array_values(array_unique(array_column($pending, 'invited_by'))));

        return array_map(fn (array $i): array => [
            'id' => $i['id'], 'workspace' => $i['workspace']['name'], 'invited_by' => $inviters[$i['invited_by']] ?? '', 'role' => $i['role'],
        ], $pending);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain\Events;

/** Someone became a member of a workspace (invitation accepted, invite link used) — after commit. */
final readonly class MemberJoined
{
    /**
     * @param  'invitation'|'link'  $via  how they came in: an invitation was addressed to them; a link
     *                                    was not (only its e-mail domain is checked)
     */
    public function __construct(public string $workspaceId, public string $sub, public string $via = 'invitation') {}
}

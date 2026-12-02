<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Infrastructure\Channels;

use App\Modules\Realtime\Application\Queries\CrdtSubjects;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * crdt.{workspaceId}.{subject}.{subjectId}, private and presence (M7.10, ADR-0024): membership
 * computed on the server, then the subject's own visibility (CrdtSubjects) in that workspace's
 * scope — whoever may read it may listen. Presence hands out sub and name from the server; the
 * awareness whisper carries positions only, and its sender is Reverb's authenticated member.
 */
final class CrdtChannel
{
    private const ULID = '/^[0-9A-HJKMNP-TV-Z]{26}$/';

    public function __construct(
        private readonly AsMember $member,
        private readonly CrdtSubjects $subjects,
    ) {}

    /** @return array{sub: string, name: string}|false */
    public function join(Authenticatable $user, string $workspaceId, string $subject, string $subjectId): array|false
    {
        if (preg_match(self::ULID, $workspaceId) !== 1 || preg_match(self::ULID, $subjectId) !== 1 || ! CrdtSubjects::enabled($subject)) {
            return false;
        }
        $sub = (string) $user->getAuthIdentifier();
        $visible = $this->member->run($sub, $workspaceId, fn (WorkspaceContext $context): bool => $this->subjects->access($context, $subject, $subjectId) !== null);

        return $visible === true ? ['sub' => $sub, 'name' => (string) ($user->getAttribute('name') ?? '')] : false;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\Events\MemberRoleChanged;
use App\Modules\Tenancy\Domain\Events\WorkspaceDeleted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-0020 / Figma 167:26622 dev note 4: a key never outlives its owner's access.
 *
 * - MemberLeft (removed, left, or gone from the organisation in ventSSO): their keys in that workspace
 *   are revoked by the system — and answer 401 even before, as the membership is checked on every call.
 * - WorkspaceDeleted: every key of the workspace, in the deletion's own transaction.
 * - AccountErased (spec 18): the erased person's keys are deleted everywhere (owner role, like the
 *   other erasure listeners) — nothing of theirs stays but the audit's ids.
 */
final class EndApiTokensWithAccess
{
    public function __construct(private readonly ManageApiTokens $tokens) {}

    public function left(MemberLeft $event): void
    {
        $count = $this->tokens->revokeAllOf($event->workspaceId, $event->sub, 'member_left');
        if ($count > 0) {
            Log::info('api_tokens_revoked', ['event' => 'api_tokens_revoked', 'workspace_id' => $event->workspaceId, 'reason' => 'member_left', 'count' => $count]);
        }
    }

    /** Owner decision 2026-12-02: a member who becomes a guest loses their keys at once (a guest holds none). */
    public function roleChanged(MemberRoleChanged $event): void
    {
        if ($event->to !== 'guest') {
            return;
        }
        $count = $this->tokens->revokeAllOf($event->workspaceId, $event->sub, 'became_guest');
        if ($count > 0) {
            Log::info('api_tokens_revoked', ['event' => 'api_tokens_revoked', 'workspace_id' => $event->workspaceId, 'reason' => 'became_guest', 'count' => $count]);
        }
    }

    public function deleted(WorkspaceDeleted $event): void
    {
        $this->tokens->revokeWorkspace($event->workspaceId);
    }

    public function erased(AccountErased $event): void
    {
        DB::connection('pgsql_owner')->table('api_tokens')->where('owner_sub', $event->sub)->delete();
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Domain\AuditRequiresTransaction;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\RequestId;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseAuditLog implements AuditLog
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly RequestId $requestId,
        private readonly Auth $auth,
        private readonly SecurityEventForwarder $forward,
    ) {}

    public function record(string $action, ?string $workspaceId, ?string $subjectType = null, ?string $subjectId = null, ?array $before = null, ?array $after = null, ?string $actorSub = null): void
    {
        // Atomic with the audited change: no committed change without its audit row (and back).
        if ($this->db->transactionLevel() === 0) {
            throw new AuditRequiresTransaction;
        }

        $actor = $actorSub ?? $this->actor();
        $row = [
            'id' => (string) Str::ulid(),
            'workspace_id' => $workspaceId,
            'actor_sub' => $actor,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'request_id' => $this->requestId->current(),
            'created_at' => now(),
        ];

        // Account-level entries need app.sub for the INSERT policy; workspace entries are written
        // inside the caller's scope (the policy checks the workspace).
        if ($workspaceId === null) {
            $this->scope->run(WorkspaceContext::personal($actor, []), fn () => $this->db->table('audit_logs')->insert($row));
        } else {
            $this->db->table('audit_logs')->insert($row);
        }

        // M5.7: the security-relevant lines on to ventSec, in this same transaction.
        $this->forward->forward($action, $subjectType, $subjectId, $before, $after, $actor, $workspaceId);
    }

    private function actor(): string
    {
        $id = $this->auth->guard()->id();

        return is_string($id) && $id !== '' ? $id : 'system';
    }
}

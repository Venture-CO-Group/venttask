<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\IdempotencyKey;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Membership;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use App\Modules\Tenancy\Domain\WorkspaceLimitReached;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** A workspace is a ventSSO organisation: ventSSO creates it, ventTask mirrors it. */
final class CreateWorkspace
{
    public function __construct(
        private readonly IdentityDirectory $directory,
        private readonly MembershipMirror $mirror,
        private readonly WorkspaceScope $scope,
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
    ) {}

    /** @param  string|null  $clientKey  the request's Idempotency-Key, if any */
    public function handle(string $sub, string $name, string $locale, ?string $clientKey = null): Membership
    {
        return $this->db->transaction(function () use ($sub, $name, $locale, $clientKey): Membership {
            // Serialises concurrent creations by the same account so the cap cannot be raced.
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:create-workspace:'.$sub]);

            $created = (int) $this->db->selectOne('select venttask_free_workspaces_created_by(?) as c', [$sub])->c;
            if ($created >= WorkspaceLimitReached::FREE_WORKSPACES_PER_ACCOUNT) {
                throw WorkspaceLimitReached::make();
            }

            // A retry with the same client key reaches the same ventSSO organisation, even when the
            // first attempt failed after ventSSO created it (the HTTP key is released on 5xx).
            $orgId = $this->directory->createOrganization(
                $sub, $name, $locale,
                $clientKey === null ? null : IdempotencyKey::for('workspace.create', $sub, $clientKey),
            );
            // If the mirror below fails, the organisation stays in ventSSO without created_by_sub
            // here; the log line lets it be reconciled.
            Log::info('workspace_organisation_created', ['event' => 'workspace_organisation_created', 'org_id' => $orgId]);

            foreach ($this->mirror->syncFor($sub) as $membership) {
                if ($membership->orgId === $orgId) {
                    $this->scope->run(WorkspaceContext::scoped($sub, $membership->workspaceId, $membership->role), function () use ($membership, $sub, $locale): void {
                        $this->db->table('workspaces')->where('id', $membership->workspaceId)
                            ->update(['created_by_sub' => $sub, 'default_locale' => $locale]);
                        $this->audit->record('workspace.created', $membership->workspaceId, 'workspace', $membership->workspaceId, null, [
                            'name' => $membership->name, 'org_id' => $membership->orgId, 'default_locale' => $locale,
                        ], $sub);
                    });

                    return $membership;
                }
            }

            throw new RuntimeException('The new organisation was not mirrored as a workspace.');
        });
    }
}

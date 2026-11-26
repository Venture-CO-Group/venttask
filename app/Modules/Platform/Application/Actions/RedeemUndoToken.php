<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\UndoExpired;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * POST /api/v1/undo/{token}. Runs in the caller's personal scope, so RLS already hides tokens of
 * workspaces they are no longer in; the token must also be theirs. Unknown or foreign → 404,
 * used or expired → 410.
 */
final class RedeemUndoToken
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly AuditLog $audit,
        private readonly Container $container,
        private readonly MembershipRole $roles,
    ) {}

    public function handle(string $sub, string $token): void
    {
        $row = $this->db->table('undo_tokens')->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();

        if ($row === null || $row->sub !== $sub) {
            throw new NotFoundHttpException;
        }
        if ($row->used_at !== null || now()->greaterThan($row->expires_at)) {
            throw new UndoExpired;
        }

        $undoable = (string) $row->undoable;
        if (! is_subclass_of($undoable, Undoable::class)) {
            throw new NotFoundHttpException;
        }

        // Re-authorise: the handler runs scoped to the token's workspace with the role the user
        // has now (RLS already proved the membership; the role may have changed since issue).
        $role = $this->roles->of($sub, (string) $row->workspace_id);
        if ($role === null) {
            throw new NotFoundHttpException;
        }

        $workspace = WorkspaceContext::scoped($sub, (string) $row->workspace_id, $role);
        $this->scope->run($workspace, function () use ($row, $undoable, $workspace): void {
            /** @var Undoable $handler */
            $handler = $this->container->make($undoable);
            $handler->undo((array) json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR), $workspace);

            $this->db->table('undo_tokens')->where('id', $row->id)->update(['used_at' => now()]);
            $this->audit->record('undo.redeemed', (string) $row->workspace_id, 'undo_token', (string) $row->id, null, ['undoable' => $undoable]);
        });
    }
}
